//! `run <title dir> --years FIRST-LAST`: `run` for each year directory of a title in turn, with
//! a pause between years to let the site and its services recover.
//!
//! A year directory is a directory directly under the title directory whose name is the year,
//! or ends in `_` and the year, such as `WC_1824`. Each year gets its own log, ledger and
//! notification, as a `run` of that directory would.
//!
//! The first year that does not finish clean stops the batch: blocked or failed issues, audit
//! differences, or an error. Years after it are not started, and the output gives the
//! `--years` that resumes from the year that stopped.

use std::fmt;
use std::fs;
use std::path::{Path, PathBuf};
use std::str::FromStr;
use std::time::Duration;

use tokio::sync::watch;
use tracing::warn;

use crate::config::Config;
use crate::error::{Error, Outcome};
use crate::report::outln;

use super::run;

/// An inclusive range of years, written `1824-1830`, or `1824` for one year.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct YearRange {
    pub first: u16,
    pub last: u16,
}

impl YearRange {
    fn contains(self, year: u16) -> bool {
        (self.first..=self.last).contains(&year)
    }

    fn from(self, first: u16) -> Self {
        Self { first, ..self }
    }
}

impl fmt::Display for YearRange {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        if self.first == self.last {
            write!(f, "{}", self.first)
        } else {
            write!(f, "{}-{}", self.first, self.last)
        }
    }
}

impl FromStr for YearRange {
    type Err = String;

    fn from_str(text: &str) -> Result<Self, Self::Err> {
        let (first, last) = text.split_once('-').unwrap_or((text, text));
        let (first, last) = (year(first)?, year(last)?);
        if first > last {
            return Err(format!("{first} is after {last}"));
        }
        Ok(Self { first, last })
    }
}

fn year(text: &str) -> Result<u16, String> {
    let text = text.trim();
    if text.len() == 4 && text.bytes().all(|b| b.is_ascii_digit()) {
        Ok(text.parse().expect("four digits fit in u16"))
    } else {
        Err(format!("{text:?} is not a four-digit year"))
    }
}

/// A year directory to run.
#[derive(Debug, PartialEq, Eq)]
struct YearDir {
    year: u16,
    path: PathBuf,
}

/// The year in a directory name: all of it, or what follows the last `_`.
fn year_of(name: &str) -> Option<u16> {
    let tail = name.rsplit_once('_').map_or(name, |(_, tail)| tail);
    year(tail).ok()
}

/// The year directories directly under `title_dir` within `years`, in year order, then name
/// order.
fn year_dirs(title_dir: &Path, years: YearRange) -> std::io::Result<Vec<YearDir>> {
    let mut found = Vec::new();
    for entry in fs::read_dir(title_dir)? {
        let entry = entry?;
        let Some(year) = entry.file_name().to_str().and_then(year_of) else {
            continue;
        };
        // Follows symlinks, as the source tree walk does for the directory it is given.
        if years.contains(year) && entry.path().is_dir() {
            found.push(YearDir {
                year,
                path: entry.path(),
            });
        }
    }
    found.sort_by(|a, b| (a.year, &a.path).cmp(&(b.year, &b.path)));
    Ok(found)
}

pub async fn run(
    config: &Config,
    title_dir: &Path,
    years: YearRange,
    options: run::Options,
    run_id: &str,
) -> Result<Outcome, Error> {
    let dirs = year_dirs(title_dir, years).map_err(|source| Error::Source {
        path: title_dir.to_owned(),
        source,
    })?;
    if dirs.is_empty() {
        eprintln!(
            "No year directories for {years} directly under {}. --years needs the title \
             directory, holding directories such as WC_1824.",
            title_dir.display()
        );
        return Ok(Outcome::Failed);
    }
    let missing: Vec<String> = (years.first..=years.last)
        .filter(|year| !dirs.iter().any(|dir| dir.year == *year))
        .map(|year| year.to_string())
        .collect();
    outln!(
        "Years to run, in order: {}",
        dirs.iter()
            .map(|dir| dir.path.display().to_string())
            .collect::<Vec<_>>()
            .join(", ")
    );
    if !missing.is_empty() {
        outln!("No directory for: {}", missing.join(", "));
    }

    // Ctrl-C between years, or while a year is checked or planned, stops the batch once the
    // year under way finishes. While a year imports, its own handler also stops the import.
    let (stop_tx, mut stop) = watch::channel(false);
    let listener = tokio::spawn(async move {
        if tokio::signal::ctrl_c().await.is_ok() {
            warn!("stopping: no year after the current one will start");
            let _ = stop_tx.send(true);
        }
    });
    let pause = Duration::from_secs(config.limits.year_pause_secs);
    let outcome = run_each(
        &dirs,
        years,
        options.yes,
        pause,
        &mut stop,
        |path| async move { run::run(config, &path, options, run_id).await },
    )
    .await;
    listener.abort();
    outcome
}

/// Runs `run_year` on each of `dirs` in turn, waiting `pause` between years when `yes`.
async fn run_each<F, Fut>(
    dirs: &[YearDir],
    years: YearRange,
    yes: bool,
    pause: Duration,
    stop: &mut watch::Receiver<bool>,
    mut run_year: F,
) -> Result<Outcome, Error>
where
    F: FnMut(PathBuf) -> Fut,
    Fut: Future<Output = Result<Outcome, Error>>,
{
    for (index, dir) in dirs.iter().enumerate() {
        outln!(
            "\n=== {} ({} of {}): {}\n",
            dir.year,
            index + 1,
            dirs.len(),
            dir.path.display()
        );
        let resume = years.from(dir.year);
        let outcome = match run_year(dir.path.clone()).await {
            Ok(outcome) => outcome,
            Err(error) => {
                outln!(
                    "\nStopped: {} could not run: {error}\nResume with --years {resume}.",
                    dir.year
                );
                return Err(error);
            }
        };
        if outcome != Outcome::Clean && *stop.borrow() {
            outln!("\nStopped with Ctrl-C. Resume with --years {resume}.");
            return Ok(outcome);
        }
        if outcome != Outcome::Clean {
            outln!(
                "\nStopped: {} did not finish clean; see above. Fix it, then resume with \
                 --years {resume}.",
                dir.year
            );
            return Ok(outcome);
        }
        let Some(next) = dirs.get(index + 1) else {
            break;
        };
        let next_range = years.from(next.year);
        if *stop.borrow() {
            outln!("\nStopped with Ctrl-C. Resume with --years {next_range}.");
            return Ok(Outcome::Failed);
        }
        // Showing plans changes nothing on the site, so there is nothing to recover from.
        if yes && !pause.is_zero() {
            outln!(
                "\nWaiting {}s before {} to let the site's services recover.",
                pause.as_secs(),
                next.year
            );
            // An error means the Ctrl-C listener is gone: wait out the pause.
            let stopped = async {
                if stop.wait_for(|stopped| *stopped).await.is_err() {
                    std::future::pending::<()>().await;
                }
            };
            if tokio::time::timeout(pause, stopped).await.is_ok() {
                outln!("\nStopped with Ctrl-C. Resume with --years {next_range}.");
                return Ok(Outcome::Failed);
            }
        }
    }
    outln!(
        "\nAll {} year directories for {years} finished clean.",
        dirs.len()
    );
    Ok(Outcome::Clean)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn ranges_parse() {
        assert_eq!(
            "1824-1830".parse::<YearRange>(),
            Ok(YearRange {
                first: 1824,
                last: 1830
            })
        );
        assert_eq!(
            "1909".parse::<YearRange>(),
            Ok(YearRange {
                first: 1909,
                last: 1909
            })
        );
        assert!("1830-1824".parse::<YearRange>().is_err());
        assert!("182-1830".parse::<YearRange>().is_err());
        assert!("1824-".parse::<YearRange>().is_err());
        assert!("18x4".parse::<YearRange>().is_err());
    }

    #[test]
    fn range_shows_as_given() {
        assert_eq!(
            "1824-1830".parse::<YearRange>().unwrap().to_string(),
            "1824-1830"
        );
        assert_eq!("1824".parse::<YearRange>().unwrap().to_string(), "1824");
    }

    #[test]
    fn years_come_from_the_name_or_its_last_field() {
        assert_eq!(year_of("WC_1824"), Some(1824));
        assert_eq!(year_of("1824"), Some(1824));
        assert_eq!(year_of("The_News_1910"), Some(1910));
        assert_eq!(year_of("TN_1910_34"), None);
        assert_eq!(year_of("WC1824"), None);
        assert_eq!(year_of("WC_18245"), None);
        assert_eq!(year_of("title.toml"), None);
    }

    #[test]
    fn year_dirs_in_the_range_are_listed_in_year_order() {
        let dir = tempfile::tempdir().unwrap();
        for name in ["WC_1826", "WC_1823", "WC_1824", "1825", "WC_1831", "notes"] {
            fs::create_dir(dir.path().join(name)).unwrap();
        }
        fs::write(dir.path().join("WC_1827"), "a file, not a year").unwrap();
        let found = year_dirs(dir.path(), "1824-1830".parse().unwrap()).unwrap();
        let names: Vec<_> = found
            .iter()
            .map(|d| (d.year, d.path.file_name().unwrap().to_str().unwrap()))
            .collect();
        assert_eq!(
            names,
            [(1824, "WC_1824"), (1825, "1825"), (1826, "WC_1826")]
        );
    }

    fn dirs(years: &[u16]) -> Vec<YearDir> {
        years
            .iter()
            .map(|&year| YearDir {
                year,
                path: PathBuf::from(format!("WC_{year}")),
            })
            .collect()
    }

    /// Runs `run_each` over 1824-1826 with each year ending as `outcomes` says, and returns
    /// the outcome, the years started and how long it took.
    async fn batch(
        outcomes: &[Outcome],
        pause: Duration,
        stop: &mut watch::Receiver<bool>,
    ) -> (Result<Outcome, Error>, Vec<PathBuf>, Duration) {
        let mut started = Vec::new();
        let mut results = outcomes.iter().copied();
        let began = std::time::Instant::now();
        let outcome = run_each(
            &dirs(&[1824, 1825, 1826]),
            "1824-1826".parse().unwrap(),
            true,
            pause,
            stop,
            |path| {
                started.push(path);
                let outcome = results.next().expect("no year runs twice");
                async move { Ok(outcome) }
            },
        )
        .await;
        (outcome, started, began.elapsed())
    }

    #[tokio::test]
    async fn every_year_runs_with_a_pause_between() {
        let (_keep, mut stop) = watch::channel(false);
        let pause = Duration::from_millis(100);
        let (outcome, started, took) = batch(&[Outcome::Clean; 3], pause, &mut stop).await;
        assert_eq!(outcome.unwrap(), Outcome::Clean);
        assert_eq!(started.len(), 3);
        // Two pauses: none after the last year.
        assert!(took >= 2 * pause && took < 3 * pause, "{took:?}");
    }

    #[tokio::test]
    async fn the_first_year_not_clean_stops_the_batch() {
        let (_keep, mut stop) = watch::channel(false);
        let outcomes = [Outcome::Clean, Outcome::Findings, Outcome::Clean];
        let (outcome, started, _) = batch(&outcomes, Duration::ZERO, &mut stop).await;
        assert_eq!(outcome.unwrap(), Outcome::Findings);
        assert_eq!(
            started,
            [PathBuf::from("WC_1824"), PathBuf::from("WC_1825")]
        );
    }

    #[tokio::test]
    async fn an_error_stops_the_batch() {
        let (_keep, mut stop) = watch::channel(false);
        let mut started = 0;
        let outcome = run_each(
            &dirs(&[1824, 1825]),
            "1824-1825".parse().unwrap(),
            true,
            Duration::ZERO,
            &mut stop,
            |path| {
                started += 1;
                async move {
                    Err(Error::Source {
                        path,
                        source: std::io::Error::other("gone"),
                    })
                }
            },
        )
        .await;
        assert!(matches!(outcome, Err(Error::Source { .. })));
        assert_eq!(started, 1);
    }

    #[tokio::test]
    async fn ctrl_c_during_the_pause_stops_at_once() {
        let (send, mut stop) = watch::channel(false);
        tokio::spawn(async move {
            tokio::time::sleep(Duration::from_millis(50)).await;
            send.send(true).unwrap();
            // Keep the sender until the batch has seen the stop.
            tokio::time::sleep(Duration::from_mins(1)).await;
        });
        let (outcome, started, took) =
            batch(&[Outcome::Clean; 3], Duration::from_mins(1), &mut stop).await;
        assert_eq!(outcome.unwrap(), Outcome::Failed);
        assert_eq!(started.len(), 1);
        assert!(took < Duration::from_secs(5), "{took:?}");
    }

    #[tokio::test]
    async fn ctrl_c_during_a_year_starts_no_other() {
        let (send, mut stop) = watch::channel(false);
        send.send(true).unwrap();
        let (outcome, started, _) = batch(&[Outcome::Clean; 3], Duration::ZERO, &mut stop).await;
        assert_eq!(outcome.unwrap(), Outcome::Failed);
        assert_eq!(started.len(), 1);
    }

    #[tokio::test]
    async fn a_lost_ctrl_c_listener_does_not_end_the_pause() {
        let (send, mut stop) = watch::channel(false);
        drop(send);
        let pause = Duration::from_millis(100);
        let (outcome, started, took) = batch(&[Outcome::Clean; 3], pause, &mut stop).await;
        assert_eq!(outcome.unwrap(), Outcome::Clean);
        assert_eq!(started.len(), 3);
        assert!(took >= 2 * pause, "{took:?}");
    }

    #[test]
    fn resuming_keeps_the_last_year() {
        let range: YearRange = "1824-1830".parse().unwrap();
        assert_eq!(range.from(1827).to_string(), "1827-1830");
        assert_eq!(range.from(1830).to_string(), "1830");
    }
}

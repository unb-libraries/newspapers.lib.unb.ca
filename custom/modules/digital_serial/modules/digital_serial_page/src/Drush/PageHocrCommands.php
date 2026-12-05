<?php

namespace Drupal\digital_serial_page\Drush;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\digital_serial_page\SerialPageHocrStore;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for page hOCR storage.
 */
class PageHocrCommands extends DrushCommands {

  /**
   * The hOCR store.
   */
  protected SerialPageHocrStore $hocrStore;

  /**
   * Constructs the commands.
   *
   * Drush instantiates every command before running any, with the services
   * of the cached container. During the deploy that adds the hOCR store, that
   * container predates it, so the store is built here from the database.
   */
  public function __construct(
    Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct();
    $this->hocrStore = new SerialPageHocrStore($database);
  }

  /**
   * Moves page hOCR from the page table into the compressed hOCR table.
   *
   * Pages are written directly and never saved, so nothing is reindexed. Safe
   * to stop and run again: each batch commits on its own, and the next run
   * resumes with the pages that still have hOCR in the page table. Run it
   * until it reports no more hOCR; the update that removes the page table's
   * hOCR columns moves any left over, but runs during deployment.
   *
   * @param array $options
   *   The command options.
   *
   * @option batch
   *   Pages to move per transaction.
   * @option limit
   *   Stop after this many pages; 0 for no limit.
   *
   * @command digital-serial-page:move-hocr
   *
   * @usage drush digital-serial-page:move-hocr --limit=1000
   *   Move the hOCR of the next 1000 pages.
   */
  public function moveHocr(array $options = ['batch' => 100, 'limit' => 0]): void {
    if (!$this->hocrStore->hasLegacyColumns()) {
      $this->logger()->success('The page table has no hOCR columns; nothing to move.');
      return;
    }
    $batch = max(1, (int) $options['batch']);
    $limit = max(0, (int) $options['limit']);
    $storage = $this->entityTypeManager->getStorage('digital_serial_page');

    [$pages, $max_id] = $this->hocrStore->pageRange();
    $this->logger()->notice("Moving the hOCR of up to $pages pages, by page ID up to $max_id.");

    $moved = 0;
    $last_id = 0;
    $started = microtime(TRUE);
    while ($limit === 0 || $moved < $limit) {
      $take = $limit === 0 ? $batch : min($batch, $limit - $moved);
      $ids = $this->hocrStore->moveLegacy($last_id, $take);
      if (empty($ids)) {
        break;
      }
      $moved += count($ids);
      // Cached pages still hold the hOCR that was moved.
      $storage->resetCache($ids);
      $last_id = end($ids);
      $rate = $moved / max(1, microtime(TRUE) - $started);
      $this->logger()->notice(sprintf('Moved %d pages, up to page ID %d of %d (%.0f pages/s).', $moved, $last_id, $max_id, $rate));
    }

    if ($limit > 0 && $moved >= $limit) {
      $this->logger()->success("Moved the hOCR of $moved pages, up to page ID $last_id. Run the command again to move the rest.");
      return;
    }
    $this->logger()->success("Moved the hOCR of $moved pages. The page table holds no more hOCR.");
  }

}

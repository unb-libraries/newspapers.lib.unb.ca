<?php

namespace Drupal\digital_serial_page;

use Drupal\Core\Database\Connection;

/**
 * Stores each page's hOCR compressed, in a table of its own.
 *
 * A page's hOCR averages about 1 MiB and is read only to highlight search
 * terms in the page viewer. Kept in the page's own table, it was read on every
 * page load: indexing, listing and tracking pages loaded gigabytes of it and
 * filled the entity cache.
 *
 * Values use the format of MariaDB's COMPRESS(): the uncompressed length as
 * four bytes, little-endian, then a zlib stream. moveLegacy() compresses in
 * the database server, and PHP reads and writes the same values.
 */
class SerialPageHocrStore {

  /**
   * The table holding the hOCR.
   */
  public const TABLE = 'digital_serial_page_hocr';

  /**
   * The page table.
   */
  public const PAGE_TABLE = 'digital_serial_page';

  /**
   * The page table's former hOCR columns, until the last update removes them.
   */
  public const LEGACY_VALUE = 'page_hocr__value';
  public const LEGACY_FORMAT = 'page_hocr__format';

  public function __construct(
    protected Connection $database,
  ) {}

  /**
   * Returns the schema of the hOCR table.
   *
   * @return array
   *   The schema definition, for hook_schema() and the update that adds it.
   */
  public static function schema(): array {
    return [
      'description' => 'The compressed hOCR of each digital serial page.',
      'fields' => [
        'page_id' => [
          'description' => 'The digital_serial_page ID.',
          'type' => 'int',
          'unsigned' => TRUE,
          'not null' => TRUE,
        ],
        'hocr' => [
          'description' => 'The hOCR, in the format of MariaDB COMPRESS().',
          'type' => 'blob',
          'size' => 'big',
          'not null' => TRUE,
        ],
      ],
      'primary key' => ['page_id'],
    ];
  }

  /**
   * Compresses hOCR into the stored format.
   */
  public static function encode(string $hocr): string {
    return pack('V', strlen($hocr)) . gzcompress($hocr, 6);
  }

  /**
   * Decompresses a stored value.
   *
   * MariaDB's COMPRESS() appends a "." to output that ends in a space; zlib
   * stops at the end of its stream and ignores it.
   *
   * @throws \UnexpectedValueException
   *   When the value cannot be decompressed.
   */
  public static function decode(string $stored): string {
    if (strlen($stored) <= 4) {
      return '';
    }
    $hocr = @gzuncompress(substr($stored, 4));
    if ($hocr === FALSE) {
      throw new \UnexpectedValueException('Stored page hOCR cannot be decompressed.');
    }
    return $hocr;
  }

  /**
   * Returns a page's hOCR, or NULL if it has none.
   */
  public function load(int $page_id): ?string {
    $stored = $this->database->select(self::TABLE, 'h')
      ->fields('h', ['hocr'])
      ->condition('page_id', $page_id)
      ->execute()
      ->fetchField();
    return $stored === FALSE ? NULL : self::decode($stored);
  }

  /**
   * Sets a page's hOCR; NULL or an empty string removes it.
   */
  public function save(int $page_id, ?string $hocr): void {
    if ($hocr === NULL || $hocr === '') {
      $this->delete([$page_id]);
      return;
    }
    $this->database->merge(self::TABLE)
      ->key('page_id', $page_id)
      ->fields(['hocr' => self::encode($hocr)])
      ->execute();
  }

  /**
   * Removes the hOCR of the given pages.
   *
   * @param int[] $page_ids
   *   The page IDs.
   */
  public function delete(array $page_ids): void {
    if (!empty($page_ids)) {
      $this->database->delete(self::TABLE)
        ->condition('page_id', $page_ids, 'IN')
        ->execute();
    }
  }

  /**
   * Determines whether the page table still has its hOCR columns.
   */
  public function hasLegacyColumns(): bool {
    return $this->database->schema()->fieldExists(self::PAGE_TABLE, self::LEGACY_VALUE);
  }

  /**
   * Returns the number of pages and the highest page ID.
   *
   * Progress through moveLegacy() is measured by page ID. Any condition on the
   * hOCR column makes InnoDB read each page's hOCR from its overflow pages,
   * so counting the pages that still have hOCR reads the whole table.
   *
   * @return int[]
   *   The page count and the highest page ID.
   */
  public function pageRange(): array {
    $row = $this->database->query('SELECT COUNT(*) AS pages, MAX(id) AS max_id FROM {' . self::PAGE_TABLE . '}')->fetchAssoc();
    return [(int) $row['pages'], (int) $row['max_id']];
  }

  /**
   * Moves hOCR out of the page table, for the next pages that still have it.
   *
   * Each moved page's hOCR is written to this table, replacing any older
   * copy, and its columns in the page table are set to NULL, so a run can
   * stop anywhere and the next one resumes. A page with empty hOCR has its
   * copy here removed.
   *
   * @param int $after_id
   *   Only pages with a greater ID are moved.
   * @param int $limit
   *   The most pages to move.
   *
   * @return int[]
   *   The IDs of the pages moved, in ascending order; empty when none were
   *   left after $after_id.
   */
  public function moveLegacy(int $after_id, int $limit): array {
    $ids = $this->legacyQuery($after_id)
      ->orderBy('p.id')
      ->range(0, $limit)
      ->execute()
      ->fetchCol();
    if (empty($ids)) {
      return [];
    }
    $ids = array_map('intval', $ids);

    $transaction = $this->database->startTransaction();
    if ($this->database->databaseType() === 'mysql') {
      // Compress in the database server, so the hOCR never leaves it.
      $this->database->query(
        'INSERT INTO {' . self::TABLE . '} (page_id, hocr)'
        . ' SELECT id, COMPRESS(' . self::LEGACY_VALUE . ') FROM {' . self::PAGE_TABLE . '}'
        . ' WHERE id IN (:ids[]) AND ' . self::LEGACY_VALUE . " <> ''"
        . ' ON DUPLICATE KEY UPDATE hocr = VALUES(hocr)',
        [':ids[]' => $ids]
      );
      // Pages cleared since an earlier move keep no copy.
      $this->database->query(
        'DELETE h FROM {' . self::TABLE . '} h INNER JOIN {' . self::PAGE_TABLE . '} p ON p.id = h.page_id'
        . ' WHERE p.id IN (:ids[]) AND (p.' . self::LEGACY_VALUE . ' IS NULL OR p.' . self::LEGACY_VALUE . " = '')",
        [':ids[]' => $ids]
      );
    }
    else {
      $values = $this->database->select(self::PAGE_TABLE, 'p')
        ->fields('p', ['id', self::LEGACY_VALUE])
        ->condition('id', $ids, 'IN')
        ->execute()
        ->fetchAllKeyed();
      foreach ($values as $id => $hocr) {
        $this->save((int) $id, $hocr);
      }
    }
    $this->database->update(self::PAGE_TABLE)
      ->fields([self::LEGACY_VALUE => NULL, self::LEGACY_FORMAT => NULL])
      ->condition('id', $ids, 'IN')
      ->execute();
    unset($transaction);

    return $ids;
  }

  /**
   * Selects the IDs of pages whose hOCR is still in the page table.
   */
  protected function legacyQuery(int $after_id) {
    $query = $this->database->select(self::PAGE_TABLE, 'p')
      ->fields('p', ['id'])
      ->condition('p.id', $after_id, '>');
    $query->condition($query->orConditionGroup()
      ->isNotNull('p.' . self::LEGACY_VALUE)
      ->isNotNull('p.' . self::LEGACY_FORMAT));
    return $query;
  }

}

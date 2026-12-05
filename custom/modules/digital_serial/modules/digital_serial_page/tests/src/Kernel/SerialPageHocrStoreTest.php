<?php

namespace Drupal\Tests\digital_serial_page\Kernel;

use Drupal\digital_serial_page\Entity\SerialPage;
use Drupal\digital_serial_page\SerialPageHocrStore;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the compressed page hOCR table and moving hOCR into it.
 *
 * Page rows are written to the database directly: saving a page moves its
 * image into the site's real files directory and reindexes its issue.
 */
#[Group('digital_serial_page')]
#[RunTestsInSeparateProcesses]
class SerialPageHocrStoreTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'datetime',
    'digital_serial',
    'digital_serial_issue',
    'digital_serial_page',
    'digital_serial_title',
    'field',
    'file',
    'image',
    'node',
    'options',
    'system',
    'text',
    'user',
  ];

  /**
   * The hOCR store.
   *
   * @var \Drupal\digital_serial_page\SerialPageHocrStore
   */
  protected $store;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('digital_serial_page');
    $this->installSchema('digital_serial_page', [SerialPageHocrStore::TABLE]);
    $this->store = $this->container->get('digital_serial_page.hocr_store');
  }

  /**
   * Writes a page row with the given hOCR in the page table.
   */
  protected function insertPage(int $id, ?string $hocr): void {
    $this->container->get('database')->insert(SerialPageHocrStore::PAGE_TABLE)
      ->fields([
        'id' => $id,
        'uuid' => $this->container->get('uuid')->generate(),
        'langcode' => 'en',
        'page_no' => (string) $id,
        'status' => 1,
        SerialPageHocrStore::LEGACY_VALUE => $hocr,
        SerialPageHocrStore::LEGACY_FORMAT => $hocr === NULL ? NULL : 'basic_html',
      ])
      ->execute();
  }

  /**
   * Returns a page's hOCR as the page table holds it.
   */
  protected function legacyValue(int $id): ?string {
    return $this->container->get('database')->select(SerialPageHocrStore::PAGE_TABLE, 'p')
      ->fields('p', [SerialPageHocrStore::LEGACY_VALUE])
      ->condition('id', $id)
      ->execute()
      ->fetchField();
  }

  /**
   * Counts the pages whose hOCR is in the page table.
   */
  protected function legacyCount(): int {
    $query = $this->container->get('database')->select(SerialPageHocrStore::PAGE_TABLE, 'p');
    $query->condition($query->orConditionGroup()
      ->isNotNull('p.' . SerialPageHocrStore::LEGACY_VALUE)
      ->isNotNull('p.' . SerialPageHocrStore::LEGACY_FORMAT));
    return (int) $query->countQuery()->execute()->fetchField();
  }

  /**
   * Tests the stored format, including MariaDB's trailing "." after a space.
   */
  public function testEncoding() {
    $hocr = '<div class="ocr_page" title="bbox 0 0 10 10"> </div> ';
    $stored = SerialPageHocrStore::encode($hocr);
    $this->assertSame(strlen($hocr), unpack('V', $stored)[1]);
    $this->assertSame($hocr, SerialPageHocrStore::decode($stored));
    $this->assertSame($hocr, SerialPageHocrStore::decode($stored . '.'));
    $this->assertSame('', SerialPageHocrStore::decode(''));

    $this->expectException(\UnexpectedValueException::class);
    SerialPageHocrStore::decode('abcdefgh');
  }

  /**
   * Tests saving, reading and removing a page's hOCR.
   */
  public function testSaveLoadDelete() {
    $this->assertNull($this->store->load(1));
    $this->store->save(1, 'one');
    $this->store->save(2, 'two');
    $this->store->save(1, 'one again');
    $this->assertSame('one again', $this->store->load(1));

    $this->store->save(1, '');
    $this->assertNull($this->store->load(1));
    $this->store->save(2, NULL);
    $this->assertNull($this->store->load(2));

    $this->store->save(3, 'three');
    $this->store->save(4, 'four');
    $this->store->delete([3, 4]);
    $this->assertNull($this->store->load(3));
    $this->assertNull($this->store->load(4));
  }

  /**
   * Tests moving hOCR out of the page table, in batches.
   */
  public function testMoveLegacy() {
    $this->insertPage(1, 'one');
    $this->insertPage(2, NULL);
    $this->insertPage(5, 'five');
    $this->insertPage(7, '');
    $this->insertPage(9, 'nine');
    // An earlier move copied page 7's hOCR, since cleared.
    $this->store->save(7, 'stale');
    // Pages created over REST have hOCR and no text format.
    $this->container->get('database')->update(SerialPageHocrStore::PAGE_TABLE)
      ->fields([SerialPageHocrStore::LEGACY_FORMAT => NULL])
      ->condition('id', 9)
      ->execute();
    $this->assertTrue($this->store->hasLegacyColumns());
    $this->assertSame(4, $this->legacyCount());
    $this->assertSame([5, 9], $this->store->pageRange());

    $this->assertSame([1, 5], $this->store->moveLegacy(0, 2));
    $this->assertSame(2, $this->legacyCount());
    $this->assertSame([7, 9], $this->store->moveLegacy(5, 10));
    $this->assertSame([], $this->store->moveLegacy(9, 10));
    $this->assertSame([], $this->store->moveLegacy(0, 10));

    $this->assertSame(0, $this->legacyCount());
    $this->assertSame('one', $this->store->load(1));
    $this->assertSame('five', $this->store->load(5));
    $this->assertSame('nine', $this->store->load(9));
    $this->assertNull($this->store->load(2));
    $this->assertNull($this->store->load(7));
    foreach ([1, 5, 7, 9] as $id) {
      $this->assertNull($this->legacyValue($id));
    }
  }

  /**
   * Tests reading hOCR from either place, and removing it with the page.
   */
  public function testPageReadsBothPlaces() {
    $this->insertPage(1, 'one');
    $this->insertPage(2, 'two');
    $this->store->moveLegacy(1, 10);
    $storage = $this->container->get('entity_type.manager')->getStorage('digital_serial_page');
    $storage->resetCache();

    $this->assertSame('one', $storage->load(1)->getPageHocr());
    $this->assertSame('two', $storage->load(2)->getPageHocr());

    // hOCR given to a page after its move is newer than the moved copy.
    $this->container->get('database')->update(SerialPageHocrStore::PAGE_TABLE)
      ->fields([SerialPageHocrStore::LEGACY_VALUE => 'two again'])
      ->condition('id', 2)
      ->execute();
    $storage->resetCache();
    $this->assertSame('two again', $storage->load(2)->getPageHocr());

    SerialPage::postDelete($storage, [2 => $storage->load(2)]);
    $this->assertNull($this->store->load(2));
  }

}

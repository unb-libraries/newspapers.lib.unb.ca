<?php

namespace Drupal\digital_serial_page\Field;

use Drupal\Core\Field\FieldItemList;
use Drupal\Core\TypedData\ComputedItemListTrait;

/**
 * A page's hOCR, read from and written to the compressed hOCR table.
 *
 * The hOCR is read only when the field is used, so loading, caching and
 * indexing a page leave it alone. A value set on the field is written when
 * the page is saved; a page saved without one keeps its hOCR.
 *
 * @see \Drupal\digital_serial_page\SerialPageHocrStore
 */
class SerialPageHocrItemList extends FieldItemList {

  use ComputedItemListTrait {
    setValue as computedSetValue;
    set as computedSet;
    appendItem as computedAppendItem;
    removeItem as computedRemoveItem;
  }

  /**
   * Whether a value was set since the page was loaded or last saved.
   *
   * @var bool
   */
  protected bool $written = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function computeValue() {
    $page = $this->getEntity();
    if ($page->isNew()) {
      return;
    }
    $hocr = \Drupal::service('digital_serial_page.hocr_store')->load((int) $page->id());
    if ($hocr !== NULL) {
      $this->list[0] = $this->createItem(0, ['value' => $hocr]);
    }
  }

  /**
   * Determines whether a value was set that saving the page must write.
   */
  public function isWritten(): bool {
    return $this->written;
  }

  /**
   * {@inheritdoc}
   */
  public function setValue($values, $notify = TRUE) {
    $this->computedSetValue($values, $notify);
    $this->written = TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function set($index, $value) {
    $this->written = TRUE;
    return $this->computedSet($index, $value);
  }

  /**
   * {@inheritdoc}
   */
  public function appendItem($value = NULL) {
    $this->written = TRUE;
    return $this->computedAppendItem($value);
  }

  /**
   * {@inheritdoc}
   */
  public function removeItem($index) {
    $this->written = TRUE;
    return $this->computedRemoveItem($index);
  }

  /**
   * {@inheritdoc}
   */
  public function onChange($delta) {
    $this->written = TRUE;
    parent::onChange($delta);
  }

  /**
   * {@inheritdoc}
   */
  public function postSave($update) {
    if ($this->written) {
      $page_id = (int) $this->getEntity()->id();
      \Drupal::service('digital_serial_page.hocr_store')->save($page_id, $this->isEmpty() ? NULL : $this->first()->value);
      $this->written = FALSE;
    }
    return FALSE;
  }

}

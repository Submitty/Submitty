<?php

namespace app\libraries;

/**
 * Class CascadingIterator
 * @package app\libraries
 *
 * An iterator that allows for sequentially iterating over each passed
 * iterator in-order, one at a time. This means that iterator2 will not be
 * called until iterator1 has been exhausted.
 */
class CascadingIterator implements \Iterator {
    /** @var \Iterator[] */
    private $iterators;
    /** @var int */
    private $iterator_key = 0;
    /** @var int  */
    private $key = 0;

    /**
     * MultiIterator constructor.
     * @param \Iterator ...$iterators
     */
    public function __construct(...$iterators) {
        $this->iterators = $iterators;
        $this->seek();
    }

    /**
     * Return the current element
     * @link http://php.net/manual/en/iterator.current.php
     * @return mixed Can return any type.
     * @since 5.0.0
     */
    public function current(): mixed {
        if ($this->iterator_key >= count($this->iterators)) {
            return null;
        }
        return $this->iterators[$this->iterator_key]->current();
    }

    /**
     * Loads the next iterator with contents or keeps the current if still valid
     */
    private function seek(): void {
        // If we aren't valid, try to get the next one
        while (count($this->iterators) > 0 && $this->iterator_key < count($this->iterators) && !$this->valid()) {
            $this->iterator_key++;
        }
    }

    /**
     * Move forward to next element
     * @link http://php.net/manual/en/iterator.next.php
     * @return void Any returned value is ignored.
     * @since 5.0.0
     */
    public function next(): void {
        $this->seek();
        $this->iterators[$this->iterator_key]->next();
        $this->key++;
        // Seek after 'next' to be sure our current iterator is valid
        $this->seek();
    }

    /**
     * Return the key of the current element
     * @link http://php.net/manual/en/iterator.key.php
     * @return mixed scalar on success, or null on failure.
     * @since 5.0.0
     */
    public function key(): mixed {
        return $this->key;
    }

    public function iteratorKey(): int {
        return $this->iterator_key;
    }

    /**
     * Checks if current position is valid
     * @link http://php.net/manual/en/iterator.valid.php
     * @return boolean The return value will be casted to boolean and then evaluated.
     * Returns true on success or false on failure.
     * @since 5.0.0
     */
    public function valid(): bool {
        return $this->iterator_key < count($this->iterators) && $this->iterators[$this->iterator_key]->valid();
    }

    /**
     * Rewind each iterator that we've used as specified by the
     * the iterator key
     */
    public function rewind(): void {
        while ($this->iterator_key >= count($this->iterators)) {
            $this->iterator_key--;
        }

        while ($this->iterator_key >= 0) {
            $this->iterators[$this->iterator_key]->rewind();
            $this->iterator_key--;
        }

        $this->key = 0;
        $this->iterator_key = 0;
        $this->seek();
    }
}

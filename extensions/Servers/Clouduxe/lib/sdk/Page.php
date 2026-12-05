<?php

declare(strict_types=1);

namespace Clouduxe;

use Clouduxe\Exception\ApiError;

/**
 * One page of a list, and every item after it (spec 6.1 and 12).
 *
 * $page->data is this page's items, with $page->hasMore and $page->nextCursor. foreach ($page as $item) walks every
 * item of every page, following nextCursor while hasMore is true: a short or even empty page with hasMore true is
 * followed. hasMore true with no nextCursor, or with the cursor that was just sent, is a broken answer and throws
 * ApiError rather than loop. A list that takes no cursor (plans, regions, images) is one page.
 *
 * @template T
 * @implements \IteratorAggregate<int, T>
 */
final class Page implements \IteratorAggregate
{
    /** @var list<T> */
    public readonly array $data;

    public readonly bool $hasMore;

    public readonly ?string $nextCursor;

    /**
     * @internal
     * @param ClouduxeObject $response the list object the API answered
     * @param \Closure(string): Page<T> $fetch fetches the page after a cursor
     * @param string|null $sent the cursor sent for this page
     */
    public function __construct(
        public readonly ClouduxeObject $response,
        private readonly \Closure $fetch,
        private readonly bool $paged,
        private readonly ?string $sent,
    ) {
        $data = $response->data;
        $this->data = is_array($data) ? array_values($data) : [];
        $this->hasMore = $response->hasMore === true;
        $next = $response->nextCursor;
        $this->nextCursor = is_string($next) ? $next : null;
    }

    /** @return \Generator<int, T> */
    public function getIterator(): \Generator
    {
        $page = $this;
        while (true) {
            foreach ($page->data as $item) {
                yield $item;
            }
            if (!$this->paged || !$page->hasMore) {
                return;
            }
            if ($page->nextCursor === null) {
                throw new ApiError('The API answered hasMore true with no nextCursor, so the list cannot continue.');
            }
            // the same cursor back would ask for the same page for ever.
            if ($page->nextCursor === $page->sent) {
                throw new ApiError('The API answered hasMore true with the cursor it was sent, so the list cannot continue.');
            }
            $page = ($this->fetch)($page->nextCursor);
        }
    }
}

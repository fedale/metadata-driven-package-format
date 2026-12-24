<?php

declare(strict_types=1);

namespace Fedale\PackageFormat\Versions;

use Fedale\PackageFormat\Document;

/**
 * One item of a package in one of its three states (installed, new, local), normalized by
 * ItemStates so that equal means "the same".
 */
final readonly class ItemState
{
    /**
     * @param string               $kind     object, field, view, form, translation
     * @param string               $id       the item's id; for a translation, "<locale>:<key by ids>"
     * @param mixed                $value    what is compared
     * @param Document             $document the document it comes from
     * @param array<string, mixed> $extra    what applying it needs besides (a translation: its locale and key as written)
     */
    public function __construct(
        public string $kind,
        public string $id,
        public mixed $value,
        public Document $document,
        public array $extra = [],
    ) {
    }

    public function key(): string
    {
        return $this->kind.':'.$this->id;
    }

    /**
     * The same value, whatever the order of its maps' keys: PostgreSQL's jsonb, where an installed
     * version is kept, orders them its own way. A list's order counts.
     */
    public function equals(?self $other): bool
    {
        return null !== $other && self::keySorted($this->value) === self::keySorted($other->value);
    }

    /**
     * A map's keys sorted, at every depth; a list keeps its order.
     */
    public static function keySorted(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }
        $value = array_map(self::keySorted(...), $value);
        if (!array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}

<?php

namespace GlpiPlugin\Itsmmigrator\Adapter\Dto;

/**
 * A knowledge-base folder as a tree path: ['IT Support', 'Laptops'] (source category, then folders down to this one).
 * It becomes a GLPI KnowbaseItemCategory. `srcId` is the folder id of the source.
 */
final class ExternalKbCategory extends ExternalItem
{
    /** @param list<string> $path names from the root down to this folder */
    public function __construct(
        string $source,
        string $srcId,
        public readonly array $path,
        ?\DateTimeImmutable $updatedAt = null,
    ) {
        parent::__construct($source, 'kb_category', $srcId, null, $updatedAt);
    }
}

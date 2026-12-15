<?php

namespace GlpiPlugin\Itsmmigrator\Adapter\Dto;

/**
 * A knowledge-base article. It becomes a GLPI KnowbaseItem in the KB category of its folder.
 *
 * `body` is the article's HTML as the source stores it; its inline images may still point at the source and are
 * brought into GLPI by the writer. `faq` is true when the source shows the article to end users (GLPI's FAQ is what
 * the self-service interface shows). `folderPath` is the path of its folder, the same as that folder's ExternalKbCategory.
 */
final class ExternalKbArticle extends ExternalItem
{
    /**
     * @param list<string> $folderPath
     * @param list<ExternalAttachment> $attachments files attached to the article
     */
    public function __construct(
        string $source,
        string $srcId,
        public readonly string $title,
        public readonly string $body,
        public readonly string $folderSrcId,
        public readonly array $folderPath,
        public readonly bool $published,
        public readonly bool $faq,
        public readonly ?string $authorRef = null,
        public readonly ?\DateTimeImmutable $createdAt = null,
        ?\DateTimeImmutable $updatedAt = null,
        public readonly array $attachments = [],
    ) {
        parent::__construct($source, 'kb_article', $srcId, $srcId, $updatedAt, $source . ':kb_article:' . $srcId);
    }
}

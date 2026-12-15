<?php

namespace GlpiPlugin\Itsmmigrator\Writer;

use GlpiPlugin\Itsmmigrator\Adapter\Dto\ExternalAttachment;
use GlpiPlugin\Itsmmigrator\Adapter\Dto\ExternalKbArticle;
use GlpiPlugin\Itsmmigrator\Adapter\Dto\ExternalKbCategory;
use GlpiPlugin\Itsmmigrator\Adapter\SourceAdapterInterface;
use GlpiPlugin\Itsmmigrator\Context;
use GlpiPlugin\Itsmmigrator\KbBody;
use GlpiPlugin\Itsmmigrator\MapRepository;
use GlpiPlugin\Itsmmigrator\Mapping;
use GlpiPlugin\Itsmmigrator\Matching\VisibleMatcher;

/**
 * Knowledge base (module `kb`, spec §4 and §4b).
 *
 * - A source folder (a path) -> a GLPI KnowbaseItemCategory: each level matched by its `completename` among the KB
 *   categories visible from the target entity, nearest entity first; a missing level is created in the target entity
 *   (is_recursive = 0) under the level above it.
 * - A source article -> a GLPI KnowbaseItem in the target entity (is_recursive = 0), in the KB category of its folder,
 *   visible in the target entity only (an Entity_KnowbaseItem row, is_recursive = 0). A draft is left out unless the
 *   run asks for drafts. The source author and dates are kept. GLPI's FAQ flag follows the folder's visibility.
 * - The article's files and its inline pictures become Documents linked to the article; each inline picture link is
 *   pointed at its GLPI Document, so the article still shows it once the source is shut down. A picture that cannot be
 *   fetched keeps its source link and is counted.
 * - Natural key (spec §5 rule 3): an article with the same name in the same KB category, visible in the target entity,
 *   is adopted (matched), not created again.
 */
final class KbWriter
{
    private DocumentStore $documents;

    public function __construct(?DocumentStore $documents = null)
    {
        $this->documents = $documents ?? new DocumentStore();
    }

    /** @return string matched | created | skipped | failed */
    public function processCategory(ExternalKbCategory $c, Context $ctx): string
    {
        $mod      = 'kb';
        $existing = MapRepository::find($c->source, 'kb_category', $c->srcId);
        if (MapRepository::decide($existing, $ctx->decideOptions()) === 'skip') {
            $ctx->counters->detail($mod, 'categories_skipped');
            return 'skipped';
        }
        if ($c->path === []) {
            $ctx->counters->add($mod, 'failed');
            $ctx->log(sprintf('kb folder %s FAILED: empty path', $c->srcId));
            return 'failed';
        }
        $rowId = 0;
        try {
            if ($existing !== null && (int) $existing['items_id'] > 0 && (string) $existing['itemtype'] === 'KnowbaseItemCategory'
                && countElementsInTable('glpi_knowbaseitemcategories', ['id' => (int) $existing['items_id']]) > 0) {
                $leaf   = (int) $existing['items_id'];
                $action = (string) $existing['action'];
            } else {
                [$leaf, $created] = $this->resolvePath($c, $ctx);
                $action = $created ? MapRepository::CREATED : MapRepository::MATCHED;
            }
            $rowId = Recorder::open($ctx, $c, $existing, 'KnowbaseItemCategory', $leaf, $action);
            Recorder::ok($ctx, $rowId);
            $ctx->counters->detail($mod, $action === MapRepository::CREATED ? 'categories_created' : 'categories_matched');
            return $action === MapRepository::CREATED ? 'created' : 'matched';
        } catch (\Throwable $e) {
            Recorder::fail($ctx, $c, $existing, $rowId, $e->getMessage());
            $ctx->counters->add($mod, 'failed');
            $ctx->log(sprintf('kb folder %s FAILED: %s', $c->srcId, $e->getMessage()));
            return 'failed';
        }
    }

    /** @return string matched | created | skipped | failed */
    public function processArticle(ExternalKbArticle $a, SourceAdapterInterface $adapter, Context $ctx): string
    {
        $mod      = 'kb';
        $existing = MapRepository::find($a->source, 'kb_article', $a->srcId);
        if (MapRepository::decide($existing, $ctx->decideOptions()) === 'skip') {
            $ctx->counters->add($mod, 'skipped');
            return 'skipped';
        }
        if (!$a->published && !$ctx->flag('include_drafts')) {
            $ctx->counters->add($mod, 'skipped');
            $ctx->counters->detail($mod, 'drafts_left_out');
            return 'skipped';
        }

        $rowId = 0;
        try {
            $target   = $ctx->targetEntity();
            $category = $this->categoryOf($a, $ctx);
            $kbId     = 0;
            $action   = MapRepository::CREATED;

            if ($existing !== null && (int) $existing['items_id'] > 0 && (string) $existing['itemtype'] === 'KnowbaseItem'
                && countElementsInTable('glpi_knowbaseitems', ['id' => (int) $existing['items_id']]) > 0) {
                $kbId   = (int) $existing['items_id'];
                $action = (string) $existing['action'];
                $ctx->log(sprintf('kb article %s: resuming on GLPI article %d', $a->srcId, $kbId));
            } elseif (($found = $this->findSame($a->title, $category, $target)) > 0) {
                $kbId   = $found;
                $action = MapRepository::MATCHED;
                $ctx->log(sprintf('kb article %s: adopted GLPI article %d (same name and category)', $a->srcId, $kbId));
            }

            $images = KbBody::externalImages($a->body, (string) ($GLOBALS['CFG_GLPI']['url_base'] ?? ''));
            if ($ctx->dryRun()) {
                $ctx->counters->add($mod, $kbId > 0 ? 'matched' : 'created');
                if ($images !== [] || $a->attachments !== []) {
                    $ctx->log(sprintf('[dry] kb article %s: %d inline picture(s), %d file(s) would be copied', $a->srcId, count($images), count($a->attachments)));
                }
                return $kbId > 0 ? 'matched' : 'created';
            }

            if ($kbId === 0) {
                $kbId = (int) (new \KnowbaseItem())->add([
                    'name'          => $a->title,
                    'answer'        => $a->body !== '' ? $a->body : '<p></p>',
                    'is_faq'        => $a->faq ? 1 : 0,
                    'users_id'      => UserRef::resolve($a->source, $a->authorRef, $ctx),
                    'entities_id'   => $target,
                    'is_recursive'  => 0,
                    '_categories'   => $category > 0 ? [$category] : [],
                    '_visibility'   => ['_type' => 'Entity', 'entities_id' => $target, 'is_recursive' => 0],
                    'date_creation' => Mapping::localDate($a->createdAt) ?? date('Y-m-d H:i:s'),
                    'date_mod'      => Mapping::localDate($a->updatedAt ?? $a->createdAt) ?? date('Y-m-d H:i:s'),
                ]);
                if ($kbId <= 0) {
                    throw new \RuntimeException('GLPI refused the article');
                }
                $action = MapRepository::CREATED;
            }
            // The map row right after the article exists (spec §5 rule 2); the rest can be completed by a retry.
            $rowId = Recorder::open($ctx, $a, $existing, 'KnowbaseItem', $kbId, $action);

            if ($action === MapRepository::CREATED) {
                $this->ensureLinks($kbId, $category, $target);
                $this->copyFiles($a, $kbId, $adapter, $ctx, $images);
            }

            Recorder::ok($ctx, $rowId);
            $ctx->counters->add($mod, $action === MapRepository::CREATED ? 'created' : 'matched');
            return $action === MapRepository::CREATED ? 'created' : 'matched';
        } catch (\Throwable $e) {
            Recorder::fail($ctx, $a, $existing, $rowId, $e->getMessage());
            $ctx->counters->add($mod, 'failed');
            $ctx->log(sprintf('kb article %s FAILED: %s', $a->srcId, $e->getMessage()));
            return 'failed';
        }
    }

    /**
     * The article's files, then its inline pictures; the pictures' links are pointed at their Documents. The answer is
     * written with $DB->update so GLPI does not move date_mod or re-run its own embedded-image handling.
     *
     * @param list<string> $images
     */
    private function copyFiles(ExternalKbArticle $a, int $kbId, SourceAdapterInterface $adapter, Context $ctx, array $images): void
    {
        foreach ($a->attachments as $att) {
            $r = $this->documents->store($att, $adapter, $ctx, 'KnowbaseItem', $kbId);
            $ctx->counters->detail('kb', $r['status'] === 'ok' ? 'files_copied' : 'files_not_copied');
            if ($r['status'] !== 'ok') {
                $ctx->log(sprintf('  kb article %s: file %s not copied (%s)', $a->srcId, $att->srcId, $r['reason']));
            }
        }
        if ($images === []) {
            return;
        }
        $root = (string) ($GLOBALS['CFG_GLPI']['root_doc'] ?? '');
        $map  = [];
        foreach ($images as $url) {
            $pic = new ExternalAttachment($a->source, KbBody::imageSrcId($a->srcId, $url), 'kb_article:' . $a->srcId, KbBody::fileName($url), $url);
            $r   = $this->documents->store($pic, $adapter, $ctx, 'KnowbaseItem', $kbId);
            if ($r['status'] === 'ok') {
                $map[$url] = $root . '/front/document.send.php?docid=' . $r['docId'] . '&itemtype=KnowbaseItem&items_id=' . $kbId;
                $ctx->counters->detail('kb', 'pictures_copied');
            } else {
                $ctx->counters->detail('kb', 'pictures_kept_at_source');
                $ctx->log(sprintf('  kb article %s: an inline picture stays at the source (%s)', $a->srcId, $r['reason']));
            }
        }
        if ($map !== []) {
            global $DB;
            $DB->update('glpi_knowbaseitems', ['answer' => KbBody::replaceImages($a->body, $map)], ['id' => $kbId]);
        }
    }

    /** The category link and the entity visibility, added only when missing (a resumed article may lack them). */
    private function ensureLinks(int $kbId, int $category, int $target): void
    {
        if ($category > 0 && countElementsInTable('glpi_knowbaseitems_knowbaseitemcategories', ['knowbaseitems_id' => $kbId, 'knowbaseitemcategories_id' => $category]) === 0) {
            (new \KnowbaseItem_KnowbaseItemCategory())->add(['knowbaseitems_id' => $kbId, 'knowbaseitemcategories_id' => $category]);
        }
        if (countElementsInTable('glpi_entities_knowbaseitems', ['knowbaseitems_id' => $kbId, 'entities_id' => $target]) === 0) {
            (new \Entity_KnowbaseItem())->add(['knowbaseitems_id' => $kbId, 'entities_id' => $target, 'is_recursive' => 0]);
        }
    }

    /** The GLPI KB category of the article's folder: from the map (the folder comes first), else found by its path. */
    private function categoryOf(ExternalKbArticle $a, Context $ctx): int
    {
        $row = MapRepository::find($a->source, 'kb_category', $a->folderSrcId);
        if ($row !== null && $row['status'] === MapRepository::OK && (int) $row['items_id'] > 0) {
            return (int) $row['items_id'];
        }
        if ($a->folderPath === []) {
            return 0;
        }
        $hit = $this->findVisible(implode(' > ', array_map('trim', $a->folderPath)), $ctx->targetEntity());
        return $hit !== null ? (int) $hit['id'] : 0;
    }

    /** An article with this name in this category (or with no category when $category is 0), visible in $target. */
    private function findSame(string $name, int $category, int $target): int
    {
        global $DB;
        $ids = [];
        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_knowbaseitems', 'WHERE' => ['name' => $name, 'entities_id' => $target]]) as $r) {
            $ids[] = (int) $r['id'];
        }
        foreach ($ids as $id) {
            $cats = [];
            foreach ($DB->request(['SELECT' => ['knowbaseitemcategories_id'], 'FROM' => 'glpi_knowbaseitems_knowbaseitemcategories', 'WHERE' => ['knowbaseitems_id' => $id]]) as $c) {
                $cats[] = (int) $c['knowbaseitemcategories_id'];
            }
            if (($category > 0 && in_array($category, $cats, true)) || ($category === 0 && $cats === [])) {
                return $id;
            }
        }
        return 0;
    }

    /** @return array{0:int,1:bool} [leaf id (0 in a dry run that would create), whether the LEAF was created] */
    private function resolvePath(ExternalKbCategory $c, Context $ctx): array
    {
        $target  = $ctx->targetEntity();
        $parent  = 0;
        $names   = [];
        $created = false;
        $last    = count($c->path) - 1;
        foreach ($c->path as $i => $name) {
            $names[] = trim((string) $name);
            $hit = $this->findVisible(implode(' > ', $names), $target);
            if ($hit !== null) {
                $parent  = (int) $hit['id'];
                $created = false;
                continue;
            }
            $created = true;
            if ($ctx->dryRun()) {
                $parent = 0;
                continue;
            }
            $parent = (int) (new \KnowbaseItemCategory())->add([
                'name'                      => trim((string) $name),
                'knowbaseitemcategories_id' => $parent,
                'comment'                   => $i === $last
                    ? sprintf('Imported from %s (folder #%s)', $c->source, $c->srcId)
                    : sprintf('Imported from %s (parent of folder #%s)', $c->source, $c->srcId),
                'entities_id'               => $target,
                'is_recursive'              => 0,
            ]);
            if ($parent <= 0) {
                throw new \RuntimeException('GLPI refused to create the KB category "' . implode(' > ', $names) . '"');
            }
        }
        return [$parent, $created];
    }

    /** @return array<string,mixed>|null */
    private function findVisible(string $completename, int $target): ?array
    {
        global $DB;
        $key  = VisibleMatcher::key($completename);
        $rows = [];
        foreach ($DB->request(['FROM' => 'glpi_knowbaseitemcategories', 'WHERE' => ['entities_id' => EntityScope::scope($target)]]) as $row) {
            if (VisibleMatcher::key((string) $row['completename']) === $key) {
                $rows[] = $row;
            }
        }
        $visible = VisibleMatcher::visible($rows, $target, EntityScope::ancestorsNearestFirst($target));
        return $visible[0] ?? null;
    }
}

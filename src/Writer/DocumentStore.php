<?php

namespace GlpiPlugin\Itsmmigrator\Writer;

use GlpiPlugin\Itsmmigrator\Adapter\Dto\ExternalAttachment;
use GlpiPlugin\Itsmmigrator\Adapter\SourceAdapterInterface;
use GlpiPlugin\Itsmmigrator\AttachmentRule;
use GlpiPlugin\Itsmmigrator\Context;
use GlpiPlugin\Itsmmigrator\MapRepository;

/**
 * One source file -> one GLPI Document in the target entity, linked to one item, mapped as src_type `document`
 * (spec §5: the map row right after add(); the same file already in the entity is reused by its sha1).
 *
 * Used by the knowledge base. TicketWriter keeps its own copy of these steps because it also writes the ticket's
 * "Attachment not imported" notes; the refusal rules (AttachmentRule) are the same for both.
 */
final class DocumentStore
{
    /** @var list<string>|null */
    private ?array $uploadable = null;

    /**
     * Store $a and link it to ($itemtype, $itemsId). Never throws for a refused file: it returns its reason.
     *
     * @return array{status:string,docId:int,reason:string} status ok | skipped
     */
    public function store(ExternalAttachment $a, SourceAdapterInterface $adapter, Context $ctx, string $itemtype, int $itemsId): array
    {
        $row = MapRepository::find($a->source, 'document', $a->srcId);
        if ($row !== null && $row['status'] === MapRepository::OK && (int) $row['items_id'] > 0
            && countElementsInTable('glpi_documents', ['id' => (int) $row['items_id']]) > 0) {
            $this->link((int) $row['items_id'], $itemtype, $itemsId, $ctx);
            return ['status' => 'ok', 'docId' => (int) $row['items_id'], 'reason' => ''];
        }

        $dir     = defined('GLPI_TMP_DIR') ? GLPI_TMP_DIR : sys_get_temp_dir();
        $docName = AttachmentRule::safeName($a->name);
        $safe    = preg_replace('/[^A-Za-z0-9._-]+/', '_', $docName) ?: 'attachment';
        $tmpName = 'itsm_' . bin2hex(random_bytes(6)) . '_' . $safe;
        $path    = rtrim((string) $dir, '/\\') . DIRECTORY_SEPARATOR . $tmpName;
        try {
            $adapter->downloadAttachment($a, $path);
            $sha = is_file($path) ? sha1_file($path) : false;
            if ($sha === false) {
                return $this->skip($a, $row, 'the file could not be downloaded', $ctx);
            }
            global $DB;
            $docId = 0;
            foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_documents', 'WHERE' => ['sha1sum' => $sha, 'entities_id' => $ctx->targetEntity(), 'is_deleted' => 0], 'LIMIT' => 1]) as $d) {
                $docId = (int) $d['id'];
            }
            $action = $docId > 0 ? MapRepository::MATCHED : MapRepository::CREATED;
            if ($docId === 0) {
                $why = AttachmentRule::refusal($docName, (int) filesize($path), (int) ($GLOBALS['CFG_GLPI']['document_max_size'] ?? 0), $this->uploadableExtensions());
                if ($why !== null) {
                    return $this->skip($a, $row, $why, $ctx);
                }
                $docId = (int) (new \Document())->add([
                    'name'                    => $a->name,
                    'comment'                 => $docName !== $a->name ? 'Original file name in the source: ' . $a->name . '. Stored as ' . $docName . ' (extension .ph_p) so that no server runs it.' : '',
                    'entities_id'             => $ctx->targetEntity(),
                    'is_recursive'            => 0,
                    '_filename'               => [$tmpName],
                    '_only_if_upload_succeed' => true,
                ]);
                if ($docId <= 0) {
                    return $this->skip($a, $row, 'GLPI refused the document', $ctx);
                }
            }
            $rowId = Recorder::open($ctx, $a, $row, 'Document', $docId, $action, ['content_hash' => $sha]);
            $this->link($docId, $itemtype, $itemsId, $ctx);
            Recorder::ok($ctx, $rowId);
            return ['status' => 'ok', 'docId' => $docId, 'reason' => ''];
        } catch (\Throwable $e) {
            return $this->skip($a, $row, 'download failed: ' . $e->getMessage(), $ctx);
        } finally {
            if (is_file($path)) {
                @unlink($path); // Document::add moves the file; this only cleans up a failure
            }
        }
    }

    private function link(int $docId, string $itemtype, int $itemsId, Context $ctx): void
    {
        if (countElementsInTable('glpi_documents_items', ['documents_id' => $docId, 'itemtype' => $itemtype, 'items_id' => $itemsId]) === 0) {
            (new \Document_Item())->add(['documents_id' => $docId, 'itemtype' => $itemtype, 'items_id' => $itemsId, 'entities_id' => $ctx->targetEntity(), 'is_recursive' => 0]);
        }
    }

    /**
     * @param array<string,mixed>|null $row
     * @return array{status:string,docId:int,reason:string}
     */
    private function skip(ExternalAttachment $a, ?array $row, string $why, Context $ctx): array
    {
        if (!$ctx->dryRun()) {
            $rowId = $row !== null ? (int) $row['id'] : (int) MapRepository::begin($ctx->sourcesId(), $a->source, 'document', $a->srcId, '', 0, MapRepository::CREATED)['id'];
            MapRepository::markSkipped($rowId, mb_substr($why, 0, 500));
        }
        return ['status' => 'skipped', 'docId' => 0, 'reason' => $why];
    }

    /** @return list<string> */
    private function uploadableExtensions(): array
    {
        global $DB;
        if ($this->uploadable === null) {
            $this->uploadable = [];
            foreach ($DB->request(['SELECT' => ['ext'], 'FROM' => 'glpi_documenttypes', 'WHERE' => ['is_uploadable' => 1]]) as $r) {
                $this->uploadable[] = strtolower((string) $r['ext']);
            }
        }
        return $this->uploadable;
    }
}

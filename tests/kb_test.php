<?php

// Knowledge base (module kb): the Freshservice reader, the inline-picture helpers and the wiring. Offline, made-up data.
require __DIR__ . '/bootstrap.php';
foreach (['Adapter/ClientException', 'Adapter/Dto/ExternalItem', 'Adapter/Dto/ExternalUser', 'Adapter/Dto/ExternalGroup', 'Adapter/Dto/ExternalCategory',
    'Adapter/Dto/ExternalKbCategory', 'Adapter/Dto/ExternalKbArticle',
    'Adapter/Dto/ExternalTicket', 'Adapter/Dto/ExternalNote', 'Adapter/Dto/ExternalTask', 'Adapter/Dto/ExternalWorklog', 'Adapter/Dto/ExternalAttachment',
    'Adapter/Dto/TicketChildren', 'Adapter/Dto/Page', 'Adapter/SourceAdapterInterface', 'Adapter/Freshservice/FreshserviceClient', 'Adapter/Freshservice/FreshserviceAdapter',
    'KbBody'] as $f) {
    require_once ITSM_ROOT . "/src/$f.php";
}

use GlpiPlugin\Itsmmigrator\Adapter\Dto\ExternalKbArticle;
use GlpiPlugin\Itsmmigrator\Adapter\Dto\ExternalKbCategory;
use GlpiPlugin\Itsmmigrator\Adapter\Freshservice\FreshserviceAdapter as A;
use GlpiPlugin\Itsmmigrator\Adapter\Freshservice\FreshserviceClient;
use GlpiPlugin\Itsmmigrator\KbBody;

// ---- cursor
check('kb cursor: null starts at folder 0 page 1', A::parseKbCursor(null) === [0, 1]);
check('kb cursor: read back', A::parseKbCursor('kb:3:7') === [3, 7]);
check('kb cursor: unreadable starts over', A::parseKbCursor('requesters:2') === [0, 1] && A::parseKbCursor('kb:x:1') === [0, 1]);

// ---- folder paths
$paths = A::folderPaths([
    ['category' => 'IT Support', 'folder' => ['id' => 11, 'name' => 'Laptops', 'visibility' => 1, 'updated_at' => '2025-01-02T03:04:05Z']],
    ['category' => 'IT Support', 'folder' => ['id' => 12, 'name' => 'Batteries', 'parent_id' => 11, 'visibility' => 3]],
    ['category' => 'Internal', 'folder' => ['id' => 13, 'name' => '', 'visibility' => 2]],
    ['category' => 'Loop', 'folder' => ['id' => 14, 'name' => 'A', 'parent_id' => 15]],
    ['category' => 'Loop', 'folder' => ['id' => 15, 'name' => 'B', 'parent_id' => 14]],
]);
check('folder path: category then folder', $paths[0]['path'] === ['IT Support', 'Laptops'] && $paths[0]['id'] === '11');
check('folder path: a sub-folder sits under its parent', $paths[1]['path'] === ['IT Support', 'Laptops', 'Batteries']);
check('folder path: a folder with no name is named by its id', $paths[2]['path'] === ['Internal', 'Folder 13']);
check('folder path: a parent loop ends the walk', $paths[3]['path'] === ['Loop', 'B', 'A'] && $paths[4]['path'] === ['Loop', 'A', 'B']);
check('folder visibility 1 and 2 are FAQ, 3 is not', $paths[0]['faq'] === true && $paths[2]['faq'] === true && $paths[1]['faq'] === false && $paths[3]['faq'] === false);
check('folder update time read as UTC', $paths[0]['updated']?->format('Y-m-d H:i:s') === '2025-01-02 03:04:05');

// ---- one article
$art = A::article([
    'id' => 501, 'title' => 'Reset &amp; unlock', 'description' => '<p>Step 1</p><img src="https://files.example.test/a/pic.png?sig=1">',
    'status' => 2, 'user_id' => 201, 'created_at' => '2024-05-01T00:00:00Z', 'updated_at' => '2024-06-01T00:00:00Z',
    'attachments' => [['id' => 9001, 'name' => 'guide.pdf', 'size' => 10, 'content_type' => 'application/pdf', 'attachment_url' => 'https://files.example.test/g.pdf']],
], $paths[0]);
check('article: title decoded, srcType kb_article, origin ref', $art->title === 'Reset & unlock' && $art->srcType === 'kb_article' && $art->originRef === 'freshservice:kb_article:501');
check('article: published, FAQ from its folder, folder path kept', $art->published && $art->faq && $art->folderSrcId === '11' && $art->folderPath === ['IT Support', 'Laptops']);
check('article: author is an agent reference', $art->authorRef === 'agent:201');
check('article: dates kept', $art->createdAt?->format('Y-m-d') === '2024-05-01' && $art->updatedAt?->format('Y-m-d') === '2024-06-01');
check('article: attachments kept, parent is the article', count($art->attachments) === 1 && $art->attachments[0]->srcId === '9001' && $art->attachments[0]->ticketSrcId === 'kb_article:501');
$draft = A::article(['id' => 502, 'title' => '', 'description_text' => "a <b>\nb", 'status' => 1], $paths[1]);
check('article: status 1 is a draft', $draft->published === false && $draft->faq === false);
check('article: no title -> "Article <id>"', $draft->title === 'Article 502');
check('article: plain text body is escaped into HTML', str_contains($draft->body, '&lt;b&gt;') && str_contains($draft->body, '<br'));
check('article: no author -> null', $draft->authorRef === null);

// ---- the module reads folder by folder, page by page, through the cursor
$calls = [];
$routes = [
    '/solutions/categories' => ['status' => 200, 'body' => json_encode(['categories' => [['id' => 1, 'name' => 'IT Support'], ['id' => 2, 'name' => 'Internal']]])],
    '/solutions/folders?category_id=1' => ['status' => 200, 'body' => json_encode(['folders' => [['id' => 11, 'name' => 'Laptops', 'visibility' => 1]]])],
    '/solutions/folders?category_id=2' => ['status' => 200, 'body' => json_encode(['folders' => [['id' => 21, 'name' => 'Network', 'visibility' => 3]]])],
    '/solutions/articles?folder_id=11&per_page=100&page=1' => ['status' => 200, 'body' => json_encode(['articles' => [['id' => 501, 'title' => 'A', 'description' => '<p>x</p>', 'status' => 2]], 'meta' => ['has_more' => true]])],
    '/solutions/articles?folder_id=11&per_page=100&page=2' => ['status' => 200, 'body' => json_encode(['articles' => [['id' => 502, 'title' => 'B', 'status' => 2]], 'meta' => ['has_more' => false]])],
    '/solutions/articles/502' => ['status' => 200, 'body' => json_encode(['article' => ['id' => 502, 'title' => 'B', 'description' => '<p>full body</p>', 'status' => 2]])],
    '/solutions/articles?folder_id=21&per_page=100&page=1' => ['status' => 200, 'body' => json_encode(['articles' => [], 'meta' => ['has_more' => false]])],
];
$transport = function (string $url, array $headers, ?string $sink) use ($routes, &$calls): array {
    $calls[] = $url;
    // The longest matching needle wins, so ".../articles/502" is not taken by the list route.
    $best = null;
    foreach ($routes as $needle => $resp) {
        if (str_contains($url, $needle) && ($best === null || strlen($needle) > strlen($best))) {
            $best = $needle;
        }
    }
    return $best !== null ? $routes[$best] + ['headers' => []] : ['status' => 404, 'headers' => [], 'body' => '{}'];
};
$ad = new A(new FreshserviceClient('https://acme.example.test', 'K', $transport, fn (float $s) => null, 0.0));
check('adapter supports kb', $ad->supports('kb'));

$p1 = $ad->fetchPage('kb', 1, null, null);
check('page 1: the folder comes before its articles', $p1->items[0] instanceof ExternalKbCategory && $p1->items[0]->path === ['IT Support', 'Laptops'] && $p1->items[1] instanceof ExternalKbArticle);
check('page 1: more pages, cursor on the same folder', $p1->hasMore && $p1->cursor === 'kb:0:2');
check('page 1: the folder count is logged', ($p1->notes[0] ?? '') === 'Knowledge base: 2 folder(s) to read');
$p2 = $ad->fetchPage('kb', 2, null, $p1->cursor);
check('page 2 of a folder: no folder item again', count($p2->items) === 1 && $p2->items[0] instanceof ExternalKbArticle);
check('an article listed without its body is read on its own', $p2->items[0]->body === '<p>full body</p>');
check('end of folder 0: next cursor is folder 1 page 1', $p2->hasMore && $p2->cursor === 'kb:1:1');
$p3 = $ad->fetchPage('kb', 3, null, $p2->cursor);
check('an empty folder still yields its category, then the module ends', count($p3->items) === 1 && $p3->items[0] instanceof ExternalKbCategory && !$p3->hasMore);
$cat = 0;
foreach ($calls as $u) {
    $cat += str_contains($u, '/solutions/categories') ? 1 : 0;
}
check('the folder list is read once per adapter object', $cat === 1);
check('every call is a read of /api/v2', array_filter($calls, fn ($u) => !str_starts_with($u, 'https://acme.example.test/api/v2/')) === []);

$empty = new A(new FreshserviceClient('https://acme.example.test', 'K', fn () => ['status' => 200, 'headers' => [], 'body' => '{"categories":[]}'], fn (float $s) => null, 0.0));
$pe = $empty->fetchPage('kb', 1, null, null);
check('no folders: an empty last page with a note', $pe->items === [] && !$pe->hasMore && str_contains($pe->notes[0] ?? '', 'no solution folders'));

// ---- inline pictures
$html = '<p>a</p><img alt="x" src="https://files.example.test/a/b%20c.png?sig=1&amp;t=2"><img src=\'https://glpi.example.test/front/document.send.php?docid=4\'>'
    . '<img src="data:image/png;base64,AAAA"><img src="/relative.png"><img src="https://files.example.test/a/b%20c.png?sig=1&amp;t=2">';
$ext = KbBody::externalImages($html, 'https://glpi.example.test/');
check('pictures: absolute source links only, once each, entities decoded', $ext === ['https://files.example.test/a/b%20c.png?sig=1&t=2']);
$new = KbBody::replaceImages($html, [$ext[0] => '/front/document.send.php?docid=7&itemtype=KnowbaseItem&items_id=3']);
check('pictures: every copy of the link is replaced, escaped', substr_count($new, 'docid=7&amp;itemtype=KnowbaseItem&amp;items_id=3') === 2 && !str_contains($new, 'files.example.test'));
check('pictures: other links and attributes stay', str_contains($new, 'alt="x"') && str_contains($new, 'docid=4') && str_contains($new, 'data:image/png') && str_contains($new, '/relative.png'));
check('pictures: no map, no change', KbBody::replaceImages($html, []) === $html);
check('picture file name from the link path', KbBody::fileName('https://x.example.test/a/b%20c.png?sig=1') === 'b c.png' && KbBody::fileName('https://x.example.test/') === 'image');
check('picture file name keeps its end when long', str_ends_with(KbBody::fileName('https://x.example.test/' . str_repeat('a', 300) . '.png'), 'a.png') && strlen(KbBody::fileName('https://x.example.test/' . str_repeat('a', 300) . '.png')) === 120);
check('picture map id is stable and short', KbBody::imageSrcId('501', 'u') === KbBody::imageSrcId('501', 'u') && KbBody::imageSrcId('501', 'u') !== KbBody::imageSrcId('502', 'u') && strlen(KbBody::imageSrcId('501', 'u')) < 60);

// ---- wiring (source text)
$engine = (string) file_get_contents(ITSM_ROOT . '/src/Engine.php');
check('engine: kb is built and dispatched', str_contains($engine, "IMPLEMENTED = ['users', 'groups', 'categories', 'kb', 'tickets']") && str_contains($engine, 'ExternalKbArticle  => $this->kb->processArticle'));
$run = (string) file_get_contents(ITSM_ROOT . '/src/Console/RunCommand.php');
check('cli: --include-drafts sets include_drafts', str_contains($run, "addOption('include-drafts'") && str_contains($run, "'include_drafts'         => \$input->getOption('include-drafts')"));
check('web: include_drafts is an allowed flag and a checkbox', str_contains((string) file_get_contents(ITSM_ROOT . '/src/WebRun.php'), "'include_drafts' => 'bool'")
    && str_contains((string) file_get_contents(ITSM_ROOT . '/src/RunView.php'), "self::check('include_drafts'"));
$w = (string) file_get_contents(ITSM_ROOT . '/src/Writer/KbWriter.php');
check('writer: drafts left out unless asked', str_contains($w, "!\$a->published && !\$ctx->flag('include_drafts')"));
check('writer: target entity, not recursive, visible in that entity only', str_contains($w, "'entities_id'   => \$target") && str_contains($w, "'is_recursive'  => 0")
    && str_contains($w, "'_visibility'   => ['_type' => 'Entity', 'entities_id' => \$target, 'is_recursive' => 0]"));
check('writer: categories through _categories (no deprecated knowbaseitemcategories_id input on the article)', str_contains($w, "'_categories'") && !preg_match("/KnowbaseItem\\(\\)\\)->add\\(\\[[^\\]]*'knowbaseitemcategories_id'/s", $w));
check('writer: the map row right after the article exists', strpos($w, "Recorder::open(\$ctx, \$a, \$existing, 'KnowbaseItem'") > strpos($w, '(new \KnowbaseItem())->add('));
check('writer: a dry run writes nothing', strpos($w, 'if ($ctx->dryRun()) {') < strpos($w, '(new \KnowbaseItem())->add('));
check('writer: picture links point at GLPI documents of the article', str_contains($w, "/front/document.send.php?docid=' . \$r['docId'] . '&itemtype=KnowbaseItem&items_id=' . \$kbId"));

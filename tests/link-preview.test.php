<?php

declare(strict_types=1);

use Causette\Http\ChatResponse;
use Causette\Messaging\LinkPreview;
use Causette\Messaging\MessageLinkPreviews;
use Causette\Messaging\PreviewHttp;
use Causette\Security\ContentSecurityPolicy;

require_once __DIR__ . '/../public_html/app/core/ChatResponse.php';

function expectPreview(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$url = 'https://news.example.org/article';
$data = ['url' => $url, 'title' => 'Article', 'description' => 'Summary', 'image' => null, 'youtube' => null];
$row = ChatResponse::messages([(object)['id' => 1, 'content' => $url, 'link_preview' => $data]])[0];
expectPreview(($row->link_preview ?? null) === $data, 'A conversation reader must receive the stored link card.');

require_once __DIR__ . '/../public_html/app/core/LinkPreview.php';

expectPreview(LinkPreview::target('Read (' . $url . ').') === $url, 'Ordinary sentence punctuation must stay outside the URL.');
expectPreview(LinkPreview::target('https://news.example.org/a_(b)') === 'https://news.example.org/a_(b)',
    'Balanced parentheses belong to the URL.');
expectPreview(LinkPreview::target('https://news.example.org/a?x=1#heading') === 'https://news.example.org/a?x=1',
    'Page fragments are local to the reader.');
expectPreview(LinkPreview::target('See http://news.example.org/article') === 'http://news.example.org/article',
    'An ordinary public HTTP link can be previewed.');

$requests = [];
$client = static function (string $target, string $kind) use (&$requests, $url): ?array {
    $requests[] = [$target, $kind];
    if ($target !== $url || $kind !== 'html') {
        return null;
    }
    return ['url' => $url, 'body' => <<<'HTML'
<!doctype html><html><head>
<meta property="og:title" content="&lt;News&gt; &amp; analysis">
<meta property="og:description" content="Résumé de l’article">
<meta property="og:image" content="/img/article.jpg">
<title>Fallback</title>
</head><body><meta property="og:title" content="Body"></body></html>
HTML];
};
$card = LinkPreview::generate($url, $client);
expectPreview($card === [
    'url' => $url, 'title' => '<News> & analysis', 'description' => 'Résumé de l’article',
    'image' => null, 'youtube' => null,
], 'Open Graph text must be decoded as text and a failed thumbnail must leave a usable card.');
expectPreview($requests === [[$url, 'html'], ['https://news.example.org/img/article.jpg', 'image']],
    'Relative thumbnails are resolved against the fetched page.');
expectPreview(LinkPreview::generate($url, static fn() => null) === null, 'Unavailable pages keep their plain link.');
$fallback = LinkPreview::generate($url, static fn() => [
    'url' => $url, 'body' => '<html><head><title>Plain site</title><meta name="description" content="Plain summary"></head></html>',
]);
expectPreview($fallback['title'] === 'Plain site' && $fallback['description'] === 'Plain summary',
    'Standard HTML metadata also yields a card.');
expectPreview(LinkPreview::generate('https://youtu.be/abcdefghijk', static fn() => null)['youtube'] === 'abcdefghijk',
    'A recognized YouTube link works even if page metadata is unavailable.');
expectPreview(LinkPreview::generate('https://youtube.com.example.org/watch?v=abcdefghijk', static fn() => null) === null,
    'An unrelated domain does not provide a YouTube player.');

$videoUrl = 'https://youtu.be/abcdefghijk?si=share-token&t=42';
$videoRequests = [];
$video = LinkPreview::generate($videoUrl, static function (string $target, string $kind) use (&$videoRequests): array {
    $videoRequests[] = [$target, $kind];
    return ['url' => $target, 'body' => json_encode([
        'title' => "A video\nwith <tags>",
        'html' => '<iframe src="https://other.example.org/player"></iframe>',
        'thumbnail_url' => 'https://other.example.org/thumbnail.jpg',
    ], JSON_THROW_ON_ERROR)];
});
expectPreview($videoRequests === [
    ['https://www.youtube.com/oembed?url=https%3A%2F%2Fwww.youtube.com%2Fwatch%3Fv%3Dabcdefghijk&format=json', 'json'],
], 'Fetch metadata for the canonical video ID without sending share parameters or fetching off-provider thumbnails.');
expectPreview($video === [
    'url' => $videoUrl, 'title' => 'A video with <tags>', 'description' => '', 'image' => null, 'youtube' => 'abcdefghijk',
], 'Use the provider video title as plain text and ignore its embed HTML.');
$untitledVideo = LinkPreview::generate($videoUrl, static fn() => [
    'url' => $videoUrl, 'body' => '<html><title>Before you continue to YouTube</title></html>',
]);
expectPreview($untitledVideo['title'] === '' && $untitledVideo['youtube'] === 'abcdefghijk',
    'An unavailable video title keeps the player available without treating an HTML interstitial as its title.');

$publicDns = static fn() => [['type' => 'A', 'ip' => '93.184.216.34']];
expectPreview(PreviewHttp::resolve('news.example.org', $publicDns) === '93.184.216.34',
    'A public DNS result can be pinned.');
expectPreview(PreviewHttp::resolve('news.example.org', static fn() => [
    ['type' => 'A', 'ip' => '93.184.216.34'], ['type' => 'AAAA', 'ipv6' => 'fd00::1'],
]) === null, 'DNS with a non-public result must be refused.');
expectPreview(PreviewHttp::url('https://news.example.org:443/article') === 'https://news.example.org:443/article'
    && PreviewHttp::url('https://news.example.org:9443/article') === null,
    'Only standard HTTP and HTTPS ports are supported.');
expectPreview(PreviewHttp::url('https://127.0.0.1/article') === null
    && PreviewHttp::url('https://user@news.example.org/article') === null,
    'Only public DNS hostnames and credential-free URLs are previewable.');

require_once __DIR__ . '/../public_html/app/core/MessageLinkPreviews.php';

final class Database
{
    public static PDO $connection;

    public static function query(string $sql, array $parameters): PDOStatement
    {
        $query = self::$connection->prepare($sql);
        $query->execute($parameters);
        return $query;
    }
}

define('CAUSETTE_LINK_PREVIEWS_SCHEMA', true);
$db = Database::$connection = new PDO('sqlite::memory:', options: [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ]);
$db->exec("CREATE TABLE chats (id INTEGER, deleted_at TEXT);
    CREATE TABLE chat_members (chat_id INTEGER, user_id INTEGER);
    CREATE TABLE messages (id INTEGER, chat_id INTEGER, user_id INTEGER, content TEXT, link_preview_data TEXT);
    CREATE TABLE thread_replies (id INTEGER, root_id INTEGER, user_id INTEGER, content TEXT, link_preview_data TEXT, deleted_at TEXT);
    INSERT INTO chats VALUES (1, NULL), (2, 'archived');
    INSERT INTO chat_members VALUES (1, 21), (1, 22), (2, 21);");
$json = json_encode($data, JSON_THROW_ON_ERROR);
foreach ([[7, 1, 21], [8, 2, 21], [9, 1, 23]] as $message) {
    Database::query('INSERT INTO messages VALUES (?, ?, ?, ?, ?)', [...$message, $url, $json]);
}
Database::query('INSERT INTO thread_replies VALUES (10, 7, 21, ?, ?, NULL)', [$url, $json]);
expectPreview(!MessageLinkPreviews::dismiss(7, null, 22), 'Another conversation member must be denied.');
expectPreview(!MessageLinkPreviews::dismiss(8, null, 21), 'The author cannot change an archived conversation.');
expectPreview(!MessageLinkPreviews::dismiss(9, null, 23), 'An author without current membership must be denied.');
expectPreview(!MessageLinkPreviews::dismiss(8, 10, 21), 'A reply from another thread must be denied.');
expectPreview(!MessageLinkPreviews::dismiss(7, 10, 22), 'Another thread reader must be denied.');
expectPreview(MessageLinkPreviews::show(Database::query('SELECT * FROM messages WHERE id = ?', [7])->fetch()) === $data,
    'Denied removals keep the preview visible.');
expectPreview(MessageLinkPreviews::dismiss(7, null, 21) && MessageLinkPreviews::dismiss(7, null, 21),
    'An author can remove their own preview and retry removal.');
$stored = Database::query('SELECT * FROM messages WHERE id = ?', [7])->fetch();
expectPreview($stored->content === $url && $stored->link_preview_data === '' && MessageLinkPreviews::show($stored) === null,
    'Removal persists without changing the message or its URL.');
expectPreview(MessageLinkPreviews::dismiss(7, 10, 21), 'An author can remove a preview from their own thread reply.');
expectPreview(MessageLinkPreviews::show((object)['content' => $url . '/updated', 'link_preview_data' => $json]) === null,
    'An older card is hidden when its destination changes.');
$legacyVideo = MessageLinkPreviews::show((object)[
    'content' => $videoUrl,
    'link_preview_data' => json_encode(array_replace($video, ['title' => 'www.youtube.com']), JSON_THROW_ON_ERROR),
]);
expectPreview($legacyVideo['title'] === '' && $legacyVideo['youtube'] === 'abcdefghijk',
    'Legacy cards with a hostname in place of the video title must keep their player and use the localized fallback.');
expectPreview(MessageLinkPreviews::show((object)[
    'content' => $videoUrl,
    'link_preview_data' => json_encode($video, JSON_THROW_ON_ERROR),
]) === $video, 'Retain the real title on a stored YouTube card.');

require_once __DIR__ . '/../public_html/app/core/Model.php';
require_once __DIR__ . '/../public_html/app/models/User.php';
require_once __DIR__ . '/../public_html/app/models/Message.php';
$db->exec("CREATE TABLE users (id INTEGER, username TEXT, user_number TEXT);
    INSERT INTO users VALUES (21, 'reader', '1000000000000021');");
$profileLink = 'https://social.example.org/@reader';
$mention = '@[1000000000000021|reader]';
expectPreview(Message::encodeMentionsForChat(1, "See $profileLink, @reader") === "See $profileLink, $mention",
    'Message mentions must preserve the URL path while still notifying a mentioned recipient.');

$canvas = imagecreatetruecolor(400, 200);
ob_start();
imagepng($canvas);
$png = ob_get_clean();
$withImage = LinkPreview::generate($url, static fn(string $target, string $kind) => [
    'url' => $target,
    'body' => $kind === 'image' ? $png : '<html><head><title>Article</title><meta property="og:image" content="/article.png"></head></html>',
]);
$thumbnail = getimagesizefromstring(base64_decode($withImage['image'], true));
expectPreview($thumbnail[0] === 320 && $thumbnail[1] === 160 && $thumbnail[2] === IMAGETYPE_JPEG,
    'A supported thumbnail is resized and re-encoded as a local JPEG.');

$message = (object)['id' => 7, 'user_id' => 21, 'link_preview' => array_replace($card, ['image' => $withImage['image']])];
$currentUserId = 21;
$isReadOnlyPublicViewer = false;
$tr = static fn(string $key): string => $key;
ob_start();
require __DIR__ . '/../public_html/app/views/partials/message-link-preview.php';
$markup = ob_get_clean();
expectPreview(str_contains($markup, '&lt;News&gt; &amp; analysis') && !str_contains($markup, '<News>')
    && str_contains($markup, 'data:image/jpeg;base64,') && str_contains($markup, '/7/link-preview/remove'),
    'The initial HTML must encode preview text, embed the locally re-encoded JPEG and offer removal to the author.');
$currentUserId = 22;
ob_start();
require __DIR__ . '/../public_html/app/views/partials/message-link-preview.php';
$markup = ob_get_clean();
expectPreview(!str_contains($markup, 'data-preview-remove'), 'Another viewer must receive no removal control in the initial HTML.');

foreach ([[$video, 'A video with &lt;tags&gt;'], [$untitledVideo, 'ui.youtube_video_title']] as [$videoCard, $expectedTitle]) {
    $message->link_preview = $videoCard;
    ob_start();
    require __DIR__ . '/../public_html/app/views/partials/message-link-preview.php';
    $markup = ob_get_clean();
    expectPreview(str_contains($markup, 'class="message-link-preview-host">YouTube</span>')
        && str_contains($markup, '<strong>' . $expectedTitle . '</strong>'),
        'The initial HTML must put the YouTube label above the escaped bold title or translated fallback.');
}

require_once __DIR__ . '/../public_html/app/core/ContentSecurityPolicy.php';
$videoOrigin = 'https://www.youtube-nocookie.com/embed/';
expectPreview(!str_contains(ContentSecurityPolicy::forPage(null), $videoOrigin)
    && str_contains(ContentSecurityPolicy::forPage(null, true), "frame-src $videoOrigin")
    && str_contains(ContentSecurityPolicy::forPage(null, true), "img-src 'self' data: blob:"),
    'Only authorized application pages may opt in to the fixed player path while keeping local image sources.');

echo "Link preview fixtures passed.\n";

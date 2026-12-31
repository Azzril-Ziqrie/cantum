<?php
// Harapan pengunjung Mangana. Disimpan di data/wishes.php (baris pertama mencegah isinya terbuka lewat web).
const FILE = __DIR__ . '/data/wishes.php';
const KEY_HASH = '$2y$10$lvJ164NAvR4NsvB4qqDMN.rerXqDRB16RsPJ.xR2iYS6XDunVjRj2';
const MAX_WISHES = 2000;
const BLOCKED = '/\b(anjing|anjg|bangsat|bajingan|kontol|memek|ngentot|jancok|goblok|tolol|pepek|perek|lonte|fuck|shit|bitch)/iu';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function out(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
function clean(string $s, int $max): string {
    $s = trim(preg_replace('/[\p{C}\s]+/u', ' ', $s) ?? '');
    preg_match('/^.{0,' . $max . '}/u', $s, $m);
    return trim($m[0] ?? '');
}
// baca-ubah-tulis dengan kunci file, supaya kiriman yang bersamaan tidak saling menimpa
function store(?callable $change = null): array {
    if (!is_dir(dirname(FILE))) @mkdir(dirname(FILE), 0775, true);
    $f = @fopen(FILE, 'c+');
    if (!$f) out(['error' => 'Storage is not writable.'], 500);
    flock($f, $change ? LOCK_EX : LOCK_SH);
    $raw = stream_get_contents($f);
    $db = json_decode(substr($raw, (int) strpos($raw, "\n") + 1), true) ?: ['seq' => 0, 'list' => []];
    if ($change) {
        $db = $change($db);
        ftruncate($f, 0);
        rewind($f);
        fwrite($f, "<?php exit; ?>\n" . json_encode($db, JSON_UNESCAPED_UNICODE));
    }
    flock($f, LOCK_UN);
    fclose($f);
    return $db;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    out(['wishes' => array_slice(store()['list'], -200)]);
}

$key = (string) ($_POST['key'] ?? '');
if ($key !== '') {   // moderator: hapus satu harapan
    if (!password_verify($key, KEY_HASH)) { sleep(1); out(['error' => 'Wrong key.'], 403); }
    $id = (int) ($_POST['delete'] ?? 0);
    $db = store($id ? function (array $db) use ($id) {
        $db['list'] = array_values(array_filter($db['list'], fn($w) => $w['id'] !== $id));
        return $db;
    } : null);
    out(['wishes' => $db['list']]);
}

$name = clean((string) ($_POST['name'] ?? ''), 24);
$text = clean((string) ($_POST['text'] ?? ''), 120);
if ($text === '') out(['error' => 'Please write your wish.'], 422);
if (preg_match(BLOCKED, "$name $text")) out(['error' => 'Please keep it polite.'], 422);
// jeda per perangkat (bukan per IP: semua tamu memakai wifi yang sama)
if (time() - (int) ($_COOKIE['wish_at'] ?? 0) < 5) out(['error' => 'Wait a moment before sending again.'], 429);

store(function (array $db) use ($name, $text) {
    if (count($db['list']) >= MAX_WISHES) out(['error' => 'The wish wall is full.'], 429);
    $db['list'][] = ['id' => ++$db['seq'], 'name' => $name, 'text' => $text];
    return $db;
});
setcookie('wish_at', (string) time(), ['expires' => time() + 60, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
out(['ok' => true]);

<?php
declare(strict_types=1);
$_SERVER['SERVER_NAME'] = 'localhost';

define('DVWA_WEB_PAGE_TO_ROOT', $argv[1] . DIRECTORY_SEPARATOR);
$_COOKIE['security'] = 'low';
require DVWA_WEB_PAGE_TO_ROOT . 'dvwa/includes/dvwaPage.inc.php';

$passed = [];
function check(string $label, bool $result): void {
    if (!$result) throw new RuntimeException("FAIL " . $label);
    $GLOBALS['passed'][] = $label;
}
function endpoint(string $name, array $get = [], array $post = []): array {
    global $_DVWA;
    $_GET = $get;
    $_POST = $post;
    http_response_code(200);
    $html = '';
    include DVWA_WEB_PAGE_TO_ROOT . "vulnerabilities/{$name}/source/low.php";
    return [http_response_code(), $html];
}
function textDom(string $fragment): DOMDocument {
    $dom = new DOMDocument();
    $dom->loadHTML('<meta charset="utf-8">' . $fragment);
    return $dom;
}
function userTests(string $driver): void {
    $GLOBALS['_DVWA']['SQLI_DB'] = $driver;
    [$status, $html] = endpoint('sqli', ['Submit'=>1, 'id'=>'0002']);
    check("$driver / find existing user", $status === 200 && str_contains($html, 'Ada') && str_contains($html, 'O&#039;Neil'));
    [$status, $html] = endpoint('sqli', ['Submit'=>1, 'id'=>'7']);
    check("$driver / empty lookup", $status === 200 && $html === '');
    [$status, $html] = endpoint('sqli_blind', ['Submit'=>1, 'id'=>'2']);
    check("$driver / existing id status", $status === 200 && str_contains($html, 'exists'));
    [$status, $html] = endpoint('sqli_blind', ['Submit'=>1, 'id'=>'7']);
    check("$driver / missing id status", $status === 404 && str_contains($html, 'MISSING'));
    foreach (['zero'=>'0','letters'=>'two','array'=>['2'],'overflow'=>'2147483648'] as $kind=>$id) {
        check("$driver / invalid id: $kind", endpoint('sqli',['Submit'=>1,'id'=>$id])[0] === 400);
    }
}
$sqlite_db_connection = new SQLite3(':memory:');
$sqlite_db_connection->exec('CREATE TABLE users(user_id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT)');
$sqlite_db_connection->exec("INSERT INTO users VALUES (2, 'Ada', 'O''Neil')");
userTests(SQLITE);
[$status, $out] = endpoint('xss_r', ['name'=>"Леся & Андрій"]);
check('reflected name / Unicode and ampersand', $status === 200 && $out === '<pre>Hello Леся &amp; Андрій</pre>');
check('reflected name / missing', endpoint('xss_r')[1] === '');
check('reflected name / wrong type', endpoint('xss_r', ['name'=>['А']])[1] === '');
$fragment = rgrGuestRow("O'Neil", 'Сума < 20 & ціна > 5');
$dom = textDom($fragment);
check('stored row / text roundtrip', str_contains($dom->textContent, "O'Neil") && str_contains($dom->textContent, 'Сума < 20 & ціна > 5'));
foreach (['English','French','Spanish','German','Italian',null,['French']] as $i=>$lang) {
    $dom = textDom('<select>'.rgrLanguageOptions($lang).'</select>');
    $xpath = new DOMXPath($dom);
    $selected = $xpath->query('//option[@selected]');
    $expected = in_array($lang, ['English','French','Spanish','German'], true) ? $lang : 'English';
    check("language / case ".($i+1), $xpath->query('//select/option')->length === 4 && $selected->length === 1 && $selected->item(0)->textContent === $expected);
}
if (getenv('RGR_DB_PORT')) {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli('127.0.0.1', getenv('RGR_DB_USER'), getenv('RGR_DB_PASSWORD'), getenv('RGR_DB_NAME'), (int)getenv('RGR_DB_PORT'));
    $db->set_charset('utf8mb4');
    $GLOBALS['___mysqli_ston'] = $db;
    $db->query('CREATE TEMPORARY TABLE users(user_id INT PRIMARY KEY,first_name VARCHAR(60),last_name VARCHAR(60))');
    $db->query("INSERT INTO users VALUES (2,'Ada','O''Neil')");
    userTests(MYSQL);
    $db->query('CREATE TEMPORARY TABLE guestbook(name VARCHAR(100),comment VARCHAR(300))');
    $db->query("INSERT INTO guestbook VALUES ('Old','A & B')");
    $note = 'Сума < 20 & ціна > 5';
    check('guestbook / insert status', endpoint('xss_s', [], ['btnSign'=>1,'txtName'=>" O'Neil ",'mtxMessage'=>$note])[0] === 200);
    $row = $db->query("SELECT name, comment FROM guestbook WHERE name <> 'Old'")->fetch_row();
    check('guestbook / original text persisted', $row === ["O'Neil", $note]);
    $rendered = dvwaGuestbook();
    check('guestbook / both entries encoded', str_contains($rendered, 'A &amp; B') && str_contains($rendered, 'Сума &lt; 20 &amp; ціна &gt; 5'));
    check('guestbook / invalid entry status', endpoint('xss_s', [], ['btnSign'=>1, 'txtName'=>[], 'mtxMessage'=>'Note'])[0] === 400);
    check('guestbook / invalid entry skipped', (int)$db->query('SELECT COUNT(*) FROM guestbook')->fetch_row()[0] === 2);
    $mariaVersion = $db->server_info;
}
echo json_encode(['php'=>PHP_VERSION, 'sqlite'=>SQLite3::version()['versionString'], 'mariadb'=>$mariaVersion ?? null, 'passed'=>count($passed), 'cases'=>$passed], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), PHP_EOL;


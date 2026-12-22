<?php
declare(strict_types=1);

// The server also uses the login key to sign archive previews, without a browser launcher.
umask(0077);
$dir = getenv('DRENGI_HOME') ?: getenv('HOME').'/.local/share/drengi';
$port = (int) (getenv('DRENGI_PORT') ?: 43187);
if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
    throw new RuntimeException('Cannot create private directory');
}
if (is_link($dir) || (fileperms($dir) & 0077) !== 0 || fileowner($dir) !== posix_geteuid()) {
    throw new RuntimeException('Drengi needs a private directory (0700)');
}
foreach (['init','login'] as $name) {
    $file = "$dir/$name";
    if (!file_exists($file)) {
        $handle = fopen($file, 'xb');
        fwrite($handle, bin2hex(random_bytes(32)));
        fclose($handle);
        chmod($file, 0444); // Only these two files are mounted as Compose secrets. Parent is private.
    }
    if (is_link($file) || !is_file($file) || filesize($file) !== 64) {
        throw new RuntimeException('Invalid local key');
    }
}
if (getenv('DRENGI_ORIGIN')) return;
if (is_link("$dir/Drengi.html")) {
    throw new RuntimeException('Invalid launcher');
}
$ticket = hash_hmac('sha256', 'local-browser', file_get_contents("$dir/login"));
$html = <<<HTML
<!doctype html><html lang="ru"><meta charset="utf-8"><meta name="referrer" content="no-referrer">
<meta name="color-scheme" content="dark"><title>Дреньги · Вход</title>
<body><form method="post" action="http://127.0.0.1:$port/session" autocomplete="off">
<input type="hidden" name="ticket" value="$ticket">
<button>Открыть Дреньги</button></form><script>document.forms[0].submit()</script></body></html>
HTML;
if (file_put_contents("$dir/Drengi.html", $html, LOCK_EX) !== strlen($html)) {
    throw new RuntimeException('Cannot save local launcher');
}
chmod("$dir/Drengi.html", 0600);

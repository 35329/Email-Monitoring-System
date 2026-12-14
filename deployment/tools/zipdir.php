<?php
// Zips a folder with forward-slash paths and Unix permissions (dirs 755, files 644, *.sh 755),
// so cPanel's extractor and `unzip` on Linux produce a correct tree. Usage:
//   php zipdir.php <folder> <output.zip>
[$self, $src, $out] = $argv + [null, null, null];
if (! $src || ! $out || ! is_dir($src)) {
    fwrite(STDERR, "usage: php zipdir.php <folder> <output.zip>\n");
    exit(2);
}
$src = rtrim(realpath($src), '/\\');
$zip = new ZipArchive;
if ($zip->open($out, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "cannot write {$out}\n");
    exit(1);
}
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
$count = 0;
foreach ($it as $path => $info) {
    $rel = str_replace('\\', '/', substr($path, strlen($src) + 1));
    if ($info->isDir()) {
        $zip->addEmptyDir($rel);
        $zip->setExternalAttributesName($rel.'/', ZipArchive::OPSYS_UNIX, (040755 << 16));
    } else {
        $zip->addFile($path, $rel);
        $mode = str_ends_with($rel, '.sh') || $rel === 'artisan' ? 0100755 : 0100644;
        $zip->setExternalAttributesName($rel, ZipArchive::OPSYS_UNIX, ($mode << 16));
        $count++;
    }
}
$zip->close();
echo "{$count} files -> {$out}\n";

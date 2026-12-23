<?php

// Bootstrap riêng của agent A5: nạp Tests\TestCase gốc nhưng đổi chốt chặn CSDL sang khdb_test_a5
// (không sửa tests/TestCase.php). Mẫu thay thế phải khớp đúng 1 lần, lệch thì dừng hẳn.
$loader = require __DIR__.'/../../vendor/autoload.php';

$src = file_get_contents(__DIR__.'/../TestCase.php');
$needle = "\$db !== 'khdb_test'";
if (substr_count($src, $needle) !== 1) {
    fwrite(STDERR, "tests/a5/bootstrap.php: không tìm thấy chốt chặn CSDL trong tests/TestCase.php\n");
    exit(1);
}
$src = str_replace($needle, "\$db !== 'khdb_test_a5'", $src);
eval('?>'.$src);

return $loader;

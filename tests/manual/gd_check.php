<?php
// Quick check — hit /image-to-pdf/gdcheck via a test route to see runtime GD state
echo json_encode([
    'gd_loaded'   => extension_loaded('gd'),
    'png_fn'      => function_exists('imagecreatefrompng'),
    'jpg_fn'      => function_exists('imagecreatefromjpeg'),
    'php_ini'     => php_ini_loaded_file(),
    'php_binary'  => PHP_BINARY,
]);

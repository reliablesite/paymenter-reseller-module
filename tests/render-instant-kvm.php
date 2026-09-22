<?php
function csrf_token() { return 'synthetic-csrf'; }
require dirname(__DIR__, 4) . '/vendor/autoload.php';
$launchUrl = '/launch';
$origins = ['https://kvmproxy-ny1.reliablesite.net'];
$compiler = new Illuminate\View\Compilers\BladeCompiler(new Illuminate\Filesystem\Filesystem, __DIR__ . '/.cache');
eval('?>' . $compiler->compileString(file_get_contents(dirname(__DIR__) . '/views/instant-kvm.blade.php')));

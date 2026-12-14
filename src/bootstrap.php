<?php

declare(strict_types=1);

// namespace TypePHP\Lang;

// use TypePHP\Lang\Internal\Autoload\TphpAutoloader;
// use TypePHP\Lang\Internal\Transpiler\Transpiler;
// use TypePHP\TypePHP;

// if (! \defined('TYPEPHP_LANG_BOOTED')) {
//     \define('TYPEPHP_LANG_BOOTED', true);

//     TphpAutoloader::register();

//     TypePHP::registerInternalPath(__DIR__);
//     TypePHP::registerPreprocessor('tphp', Transpiler::transpile(...));
//     TypePHP::registerClassLocator(TphpAutoloader::findFile(...));

//     // Idempotent; guarantees Phase 1 runs on .tphp even when TYPEPHP_DISABLE=true
//     // (while Phase 2 checks remain completely off when TypePHP is disabled).
//     TypePHP::boot();
// }

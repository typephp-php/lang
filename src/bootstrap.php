<?php

declare(strict_types=1);

namespace TypePHP\Lang;

use TypePHP\Internal\Util\Config as TypePHPConfig;
use TypePHP\TypePHP;

if (! \defined('TYPEPHP_LANG_BOOTED')) {
    \define('TYPEPHP_LANG_BOOTED', true);

    TypePHP::registerInternalPath(__DIR__);

    $argv = isset($_SERVER['argv']) && \is_array($_SERVER['argv']) ? $_SERVER['argv'] : [];
    $mode = Lang::resolveBootMode($argv);

    if ($mode === 'full') {
        if (TypePHPConfig::isAutoBootEnabled()) {
            Lang::boot();
        } else {
            Lang::bootPreprocessorOnly();
        }
    } elseif ($mode === 'preprocessor') {
        Lang::bootPreprocessorOnly();
    } elseif ($mode === 'skip') {
        $checkAutoload = getenv('TPHP_CHECK_AUTOLOAD');
        if (\is_string($checkAutoload) && $checkAutoload !== '' && is_file($checkAutoload)) {
            require_once $checkAutoload;
        }
    }
}

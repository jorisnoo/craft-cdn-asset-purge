<?php

namespace {
    require_once dirname(__DIR__) . '/vendor/yiisoft/yii2/Yii.php';
    require_once dirname(__DIR__) . '/vendor/craftcms/cms/src/Craft.php';
}

namespace Noo\CraftCdnAssetPurge {
    // Captures the module's shutdown functions, so tests can run them on demand.
    function register_shutdown_function(callable $callback): void
    {
        $GLOBALS['shutdownFunctions'][] = $callback;
    }
}

<?php

declare(strict_types=1);

// Locates the Composer autoloader whether the example runs from the repository or from a consumer's vendor/ copy.
$found = false;
foreach ([__DIR__ . '/../vendor/autoload.php', __DIR__ . '/../../../autoload.php'] as $autoload) {
    if (is_file($autoload)) {
        require_once $autoload;
        $found = true;
        break;
    }
}
if (!$found) {
    fwrite(STDERR, "Run `composer install` first.\n");
    exit(2);
}

// The MVC example's controller is autoloaded in development only; register it for installed copies too.
spl_autoload_register(static function (string $class): void {
    $prefix = 'GouveaTech\\Persistence\\Examples\\Mvc\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/mvc/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

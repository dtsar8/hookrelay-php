<?php
declare(strict_types=1);

/** Tiny PSR-4 autoloader (App\Foo -> src/Foo.php) so the app runs without composer install. */
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'App\\')) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

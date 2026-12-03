<?php
$appPath = '/var/www/html/bootstrap/app.php';
$app = file_get_contents($appPath);
if (!str_contains($app, 'HandleInertiaRequests')) {
    $app = str_replace(
        '->withMiddleware(function (Middleware $middleware): void {',
        "->withMiddleware(function (Middleware \$middleware): void {
        \$middleware->web(append: [
            \App\Http\Middleware\HandleInertiaRequests::class,
        ]);",
        $app
    );
    // Fallback if return type omitted in generated file
    if (!str_contains($app, 'HandleInertiaRequests')) {
        $app = str_replace(
            '->withMiddleware(function (Middleware $middleware) {',
            "->withMiddleware(function (Middleware \$middleware) {
        \$middleware->web(append: [
            \App\Http\Middleware\HandleInertiaRequests::class,
        ]);",
            $app
        );
    }
    file_put_contents($appPath, $app);
}
echo "Configured HandleInertiaRequests middleware.
";

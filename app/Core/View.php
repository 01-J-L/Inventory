<?php

declare(strict_types=1);

namespace App\Core;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Plain-PHP templates in app/Views.
 *
 *   View::render('home/index', ['title' => 'Home'])          // wrapped in layouts/app
 *   View::render('errors/404', [...], 'layouts/minimal')
 *   View::render('receipts/print', [...], null)              // no layout
 *
 * Inside a template, print every dynamic value with e(): <?= e($name) ?>.
 * The page body is available to the layout as $content (already-built HTML).
 */
final class View
{
    public static function render(string $template, array $data = [], ?string $layout = 'layouts/app'): string
    {
        $content = self::renderFile(self::resolve($template), $data);
        if ($layout === null) {
            return $content;
        }
        return self::renderFile(self::resolve($layout), $data + ['content' => $content]);
    }

    /** Renders a partial from inside another template. */
    public static function partial(string $template, array $data = []): string
    {
        return self::renderFile(self::resolve($template), $data);
    }

    /** Renders a reusable component from app/Views/components. */
    public static function component(string $name, array $data = []): string
    {
        return self::renderFile(self::resolve('components/' . $name), $data);
    }

    private static function resolve(string $template): string
    {
        // Template names are chosen by code, but reject anything path-like anyway.
        if (!preg_match('#^[a-z0-9_\-]+(/[a-z0-9_\-]+)*$#i', $template)) {
            throw new InvalidArgumentException("Invalid view name: {$template}");
        }
        $file = base_path('app/Views/' . $template . '.php');
        if (!is_file($file)) {
            throw new RuntimeException("View not found: {$template}");
        }
        return $file;
    }

    private static function renderFile(string $__file, array $__data): string
    {
        extract($__data, EXTR_SKIP);
        $level = ob_get_level();
        ob_start();
        try {
            require $__file;
        } catch (Throwable $e) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            throw $e;
        }
        return (string) ob_get_clean();
    }
}

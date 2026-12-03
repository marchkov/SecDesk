<?php

declare(strict_types=1);

namespace SecDesk\Services;

use SecDesk\Support\Escaper;

final class View
{
    private string $requestPath = '/';

    public function __construct(
        private readonly string $viewsPath,
        private readonly Translator $translator,
    ) {
    }

    public function setRequestPath(string $path): void
    {
        $this->requestPath = $path === '' ? '/' : $path;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function render(string $template, array $data = [], ?string $layout = 'layouts/main'): string
    {
        $content = $this->renderFile($template, $data);
        if ($layout === null) {
            return $content;
        }
        return $this->renderFile($layout, array_merge($data, [
            'content' => $content,
            'navPath' => $data['navPath'] ?? $this->requestPath,
        ]));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderFile(string $template, array $data): string
    {
        $path = $this->viewsPath . '/' . $template . '.php';
        if (!is_file($path)) {
            throw new \RuntimeException(sprintf('View not found: %s', $template));
        }

        $t = fn (string $key, array $replace = []): string => $this->translator->get($key, $replace);
        $e = fn (?string $value): string => Escaper::html($value);

        extract($data, EXTR_SKIP);
        ob_start();
        include $path;
        $html = ob_get_clean();
        return is_string($html) ? $html : '';
    }
}

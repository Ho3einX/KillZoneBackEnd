<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Static (file based) configuration. Lives outside the web root
 * (config.php at the project root, values may come from .env).
 * Runtime-editable business settings live in the database (SettingsService).
 */
final class Config
{
    private array $items;

    public function __construct(array $items)
    {
        $this->items = $items;
    }

    public static function fromFile(string $file): self
    {
        if (!is_file($file)) {
            throw new \RuntimeException('Configuration file not found. Copy config.example.php to config.php.');
        }
        $items = require $file;
        return new self(is_array($items) ? $items : []);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $node = $this->items;
        foreach (explode('.', $key) as $seg) {
            if (!is_array($node) || !array_key_exists($seg, $node)) {
                return $default;
            }
            $node = $node[$seg];
        }
        return $node;
    }

    public function set(string $key, mixed $value): void
    {
        $node = &$this->items;
        foreach (explode('.', $key) as $seg) {
            if (!isset($node[$seg]) || !is_array($node[$seg])) {
                $node[$seg] = [];
            }
            $node = &$node[$seg];
        }
        $node = $value;
    }

    public function all(): array
    {
        return $this->items;
    }
}

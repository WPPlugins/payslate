<?php

declare(strict_types=1);

namespace PaySlate\Support;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class Container
{
    /** @var array<string, callable(self): object> */
    private array $factories = [];

    /** @var array<string, object> */
    private array $services = [];

    /**
     * @template T of object
     * @param class-string<T> $id
     * @param callable(self): T $factory
     */
    public function set(string $id, callable $factory): void
    {
        $this->factories[$id] = $factory;
        unset($this->services[$id]);
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    public function get(string $id)
    {
        if (isset($this->services[$id])) {
            /** @var T $service */
            $service = $this->services[$id];
            return $service;
        }

        if (!isset($this->factories[$id])) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception text is not rendered.
            throw new \InvalidArgumentException('Unknown service: ' . $id);
        }

        /** @var T $service */
        $service = ($this->factories[$id])($this);
        $this->services[$id] = $service;

        return $service;
    }

    public function has(string $id): bool
    {
        return isset($this->factories[$id]) || isset($this->services[$id]);
    }
}

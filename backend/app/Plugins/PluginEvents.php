<?php

/*
 * This file is part of FeatherPanel.
 *
 * Copyright (C) 2025 MythicalSystems Studios
 * Copyright (C) 2025 FeatherPanel Contributors
 * Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * See the LICENSE file or <https://www.gnu.org/licenses/>.
 */

namespace App\Plugins;

class PluginEvents
{
    public static $instance;
    /**
     * All listeners for the specified event.
     */
    protected array $listeners = [];

    /**
     * Returns the current instance of the PluginEvent class.
     */
    public static function getInstance(): PluginEvents
    {
        if (!self::$instance instanceof self) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Adds a listener for the specified event.
     *
     * @param string $event the name of the event
     * @param callable $listener the listener function to be added
     *
     * @return static returns the current instance of the PluginEvent class
     */
    public function on(string $event, callable $listener): static
    {
        if (!isset($this->listeners[$event])) {
            $this->listeners[$event] = [];
        }

        $plugin = self::inferPlugin($listener);
        if ($plugin === null) {
            try {
                $plugin = PluginIsolation::currentPlugin();
            } catch (\Throwable $e) {
                $plugin = null;
            }
        }

        $this->listeners[$event][] = [
            'listener' => $listener,
            'plugin' => $plugin,
        ];

        return $this;
    }

    /**
     * Removes a listener for the specified event.
     *
     * @param string $event the name of the event
     * @param callable $listener the listener function to be removed
     */
    public function removeListener(string $event, callable $listener): void
    {
        if (!isset($this->listeners[$event])) {
            return;
        }

        foreach ($this->listeners[$event] as $index => $entry) {
            $candidate = is_array($entry) && isset($entry['listener']) ? $entry['listener'] : $entry;
            if ($candidate === $listener) {
                unset($this->listeners[$event][$index]);
                if (count($this->listeners[$event]) === 0) {
                    unset($this->listeners[$event]);
                } else {
                    $this->listeners[$event] = array_values($this->listeners[$event]);
                }

                return;
            }
        }
    }

    /**
     * Removes all listeners for the specified event or all events if no event is specified.
     *
     * @param string|null $event the name of the event (optional)
     */
    public function removeAllListeners(?string $event = null): void
    {
        if ($event !== null) {
            unset($this->listeners[$event]);
        } else {
            $this->listeners = [];
        }
    }

    /**
     * Removes all listeners for the specified event or all events if no event is specified.
     *
     * @param string|null $event the name of the event (optional)
     */
    public function listeners(?string $event = null): array
    {
        if ($event === null) {
            $events = [];
            foreach (array_keys($this->listeners) as $eventName) {
                $events[$eventName] = self::unwrapListeners($this->listeners[$eventName] ?? []);
            }

            return $events;
        }

        return self::unwrapListeners($this->listeners[$event] ?? []);
    }

    /**
     * Emits the specified event and triggers all associated listeners.
     *
     * @param string $event the name of the event
     * @param array $arguments the arguments to be passed to the listeners (optional)
     */
    public function emit(string $event, array $arguments = []): void
    {
        $args = array_values($arguments);
        foreach ($this->entries($event) as $entry) {
            self::invokeEntry($event, $entry, $args);
        }
    }

    /**
     * Pass $value through every listener. A non-null return replaces the value.
     * Returning false cancels the event when the caller treats false as a stop.
     */
    public function filter(string $event, mixed $value, mixed ...$args): mixed
    {
        foreach ($this->entries($event) as $entry) {
            $result = self::invokeEntry($event, $entry, array_merge([$value], $args));
            if ($result !== null) {
                $value = $result;
            }
        }

        return $value;
    }

    /**
     * Like filter(), but false or ['cancel' => true] stops later listeners from replacing it.
     */
    public function filterCancellable(string $event, mixed $value, mixed ...$args): mixed
    {
        foreach ($this->entries($event) as $entry) {
            $result = self::invokeEntry($event, $entry, array_merge([$value], $args));
            if ($result === null) {
                continue;
            }
            $value = $result;
            if ($result === false || (is_array($result) && !empty($result['cancel']))) {
                break;
            }
        }

        return $value;
    }

    /**
     * Run listeners until one returns a non-null value, then stop.
     */
    public function until(string $event, mixed ...$args): mixed
    {
        foreach ($this->entries($event) as $entry) {
            $result = self::invokeEntry($event, $entry, $args);
            if ($result !== null) {
                return $result;
            }
        }

        return null;
    }

    /**
     * @param list<mixed> $entries
     *
     * @return list<callable>
     */
    private static function unwrapListeners(array $entries): array
    {
        $out = [];
        foreach ($entries as $entry) {
            if (is_array($entry) && isset($entry['listener']) && is_callable($entry['listener'])) {
                $out[] = $entry['listener'];
            } elseif (is_callable($entry)) {
                $out[] = $entry;
            }
        }

        return $out;
    }

    /**
     * @return list<array{listener: callable, plugin: ?string}>
     */
    private function entries(string $event): array
    {
        $out = [];
        foreach (array_values($this->listeners[$event] ?? []) as $entry) {
            if (is_array($entry) && isset($entry['listener']) && is_callable($entry['listener'])) {
                $out[] = [
                    'listener' => $entry['listener'],
                    'plugin' => isset($entry['plugin']) && is_string($entry['plugin']) ? $entry['plugin'] : null,
                ];
            } elseif (is_callable($entry)) {
                $out[] = [
                    'listener' => $entry,
                    'plugin' => self::inferPlugin($entry),
                ];
            }
        }

        return $out;
    }

    /**
     * @param array{listener: callable, plugin: ?string} $entry
     */
    private static function invokeEntry(string $event, array $entry, array $args): mixed
    {
        $listener = $entry['listener'];
        $plugin = $entry['plugin'] ?? self::inferPlugin($listener);
        if (is_string($plugin) && $plugin !== '') {
            try {
                if (PluginIsolation::shouldSkip($plugin)) {
                    return null;
                }
            } catch (\Throwable $ignored) {
            }
        }

        try {
            return $listener(...$args);
        } catch (\Throwable $e) {
            $owner = (is_string($plugin) && $plugin !== '') ? $plugin : 'unknown';
            try {
                PluginIsolation::fail($owner, 'event', $e, $event);
            } catch (\Throwable $ignored) {
            }

            return null;
        }
    }

    private static function inferPlugin(callable $listener): ?string
    {
        $class = '';
        if (is_array($listener)) {
            $target = $listener[0];
            $class = is_object($target) ? $target::class : (string) $target;
        } elseif (is_object($listener) && !$listener instanceof \Closure) {
            $class = $listener::class;
        }
        if ($class === '') {
            return null;
        }

        $prefix = 'App\\Addons\\';
        if (!str_starts_with($class, $prefix)) {
            return null;
        }
        $rest = substr($class, strlen($prefix));
        $plugin = strstr($rest, '\\', true);
        if ($plugin === false) {
            $plugin = $rest;
        }

        return $plugin !== '' ? $plugin : null;
    }
}

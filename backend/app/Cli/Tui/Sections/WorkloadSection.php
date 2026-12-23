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

namespace App\Cli\Tui\Sections;

use App\Cli\Tui\Tui;
use App\Cli\Tui\Action;
use App\Cli\Tui\Section;
use App\Cli\Tui\Modals\Field;
use App\Cli\Tui\Modals\LogModal;
use App\Cli\Tui\Modals\FormModal;
use App\Cli\Tui\Modals\InfoModal;
use App\Cli\Tui\Modals\ConfirmModal;

/**
 * Shared behaviour of game servers, VDS and webspaces: power, suspension,
 * live state and logs.
 */
abstract class WorkloadSection extends Section
{
    public function columns(): array
    {
        return ['ID' => 5, 'Name' => 0, 'Owner' => 16, 'Node' => 14, 'Status' => 12];
    }

    public function cells(array $row): array
    {
        $state = (string) ($row['state'] ?? $row['status'] ?? '-');
        $status = match (true) {
            $this->isSuspended($row) => ['suspended', 'danger'],
            $state === 'running' => ['running', 'success'],
            default => [$state, 'muted'],
        };

        return [(string) $row['id'], $this->name($row), $row['owner'] ?? '-', $row['node'] ?? '-', $status];
    }

    public function open(Tui $tui, array $row): void
    {
        $tui->open(new InfoModal($this->name($row), $row));
    }

    public function actions(?array $row): array
    {
        if ($row === null) {
            return [];
        }
        $actions = [];
        foreach ($this->powerActions() as $key => $action) {
            $actions[] = $this->powerAction($key, $action);
        }
        $actions[] = $this->isSuspended($row)
            ? new Action('u', 'unsuspend', $this->openUnsuspend(...))
            : new Action('u', 'suspend', $this->openSuspend(...));
        if ($this->hasLogs()) {
            $actions[] = new Action('l', 'logs', function (Tui $tui, array $row): void {
                $tui->open(new LogModal($this->name($row), $this->logs($row)));
            });
        }

        return $actions;
    }

    /** @return array<string, string> key => power action */
    abstract protected function powerActions(): array;

    /** @param array<string, mixed> $row */
    abstract protected function power(array $row, string $action): void;

    /** @param array<string, mixed> $row */
    abstract protected function suspend(array $row, string $reason): void;

    /** @param array<string, mixed> $row */
    abstract protected function unsuspend(array $row): void;

    /** @param array<string, mixed> $row */
    protected function name(array $row): string
    {
        return (string) $row['name'];
    }

    /** @param array<string, mixed> $row */
    protected function isSuspended(array $row): bool
    {
        return (bool) $row['suspended'];
    }

    /** Whether a suspension records a reason. */
    protected function asksReason(): bool
    {
        return true;
    }

    protected function hasLogs(): bool
    {
        return true;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return list<string>
     */
    protected function logs(array $row): array
    {
        return [];
    }

    private function powerAction(string $key, string $action): Action
    {
        return new Action($key, $action, function (Tui $tui, array $row) use ($action): void {
            $name = $this->name($row);
            $run = function () use ($row, $action, $name): string {
                $this->power($row, $action);

                return "Sent $action to $name";
            };
            if ($action === 'start') {
                $tui->attempt($run);

                return;
            }
            $warning = $action === 'kill' ? ' Unsaved data is lost.' : '';
            $tui->open(new ConfirmModal(ucfirst($action), ucfirst($action) . " $name?$warning", $run));
        });
    }

    /** @param array<string, mixed> $row */
    private function openSuspend(Tui $tui, array $row): void
    {
        $name = $this->name($row);
        if (!$this->asksReason()) {
            $tui->open(new ConfirmModal('Suspend', "Suspend $name? It goes offline.", function () use ($row, $name): string {
                $this->suspend($row, '');

                return "Suspended $name";
            }));

            return;
        }
        $tui->open(new FormModal("Suspend $name", [
            Field::text('reason', 'Reason'),
        ], function (array $values) use ($row, $name): string {
            $this->suspend($row, $values['reason']);

            return "Suspended $name";
        }, 'It is stopped, and the owner gets the reason by e-mail.'));
    }

    /** @param array<string, mixed> $row */
    private function openUnsuspend(Tui $tui, array $row): void
    {
        $name = $this->name($row);
        $tui->open(new ConfirmModal('Unsuspend', "Unsuspend $name?", function () use ($row, $name): string {
            $this->unsuspend($row);

            return "Unsuspended $name";
        }));
    }
}

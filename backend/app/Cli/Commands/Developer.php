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

namespace App\Cli\Commands;

use App\Cli\App;
use App\Cli\CommandBuilder;
use App\Cli\Support\Output;
use App\Cli\Support\Arguments;
use App\Cli\Support\Subcommands;
use App\Cli\Support\CliException;

class Developer extends App implements CommandBuilder
{
    private const PID_DIR = '/tmp/featherpanel-dev';
    private const PID_FILE = '/tmp/featherpanel-dev/vscode-tunnel.pid';
    private const LOG_FILE = '/tmp/featherpanel-dev/vscode-tunnel.log';
    private const TUNNEL_INFO_FILE = '/tmp/featherpanel-dev/vscode-tunnel-info.txt';

    public static function execute(array $args): void
    {
        $inContainer = static fn (\Closure $run): \Closure => static function (Arguments $args) use ($run): void {
            if (!self::isInDockerContainer()) {
                throw new CliException('This only works inside the FeatherPanel backend container (/var/www/html)');
            }
            $run($args);
        };
        Subcommands::run(null, $args, self::getSubCommands(), [
            'start' => $inContainer(self::startServer(...)),
            'stop' => $inContainer(self::stopServer(...)),
            'status' => $inContainer(self::checkStatus(...)),
            'logs' => $inContainer(self::showLogs(...)),
        ], ['lines'], [], needsPanel: false);
    }

    public static function getDescription(): string
    {
        return 'Edit the panel from your browser through a VS Code Tunnel (Docker installs)';
    }

    public static function getSubCommands(): array
    {
        return [
            'start' => 'Install VS Code if needed and start the tunnel',
            'stop' => 'Stop the tunnel',
            'status' => 'Show whether the tunnel runs, and its address',
            'logs' => 'Show the tunnel log: developer logs [lines]',
        ];
    }

    private static function startServer(): void
    {
        // Check if already running
        if (self::isRunning()) {
            $pid = self::getPid();
            Output::line('Developer server is already running (PID: ' . $pid . ')');
            Output::line('Use featherpanel developer stop to stop it first');

            return;
        }

        Output::line('Starting Developer Server...');

        // Find the setup script
        $backendDir = dirname(__DIR__, 3);
        $scriptPath = $backendDir . '/setup-code-prod.sh';

        // Also check common locations
        if (!file_exists($scriptPath)) {
            $scriptPath = '/var/www/html/setup-code-prod.sh';
        }
        if (!file_exists($scriptPath)) {
            $scriptPath = '/var/www/featherpanel/backend/setup-code-prod.sh';
        }

        // Check if script exists
        if (!file_exists($scriptPath)) {
            throw new CliException('The setup script setup-code-prod.sh was not found in ' . $backendDir);
        }

        // Make sure script is executable
        if (!is_executable($scriptPath)) {
            chmod($scriptPath, 0755);
        }

        // Create PID directory
        if (!is_dir(self::PID_DIR)) {
            mkdir(self::PID_DIR, 0755, true);
        }

        Output::line('Running setup script...');
        Output::line('This will install VS Code and start the tunnel.');
        Output::line('You will see the authentication output below.');
        Output::line();

        // Run the setup script and show output in real-time
        // Use passthru to show output directly to the user
        Output::line('Starting setup (this may take a few minutes)...');
        Output::line();

        // Flush output buffer to show messages immediately
        if (function_exists('ob_flush')) {
            ob_flush();
            flush();
        }

        // Run script and capture output line by line to show progress
        $descriptorspec = [
            0 => ['pipe', 'r'],  // stdin
            1 => ['pipe', 'w'],  // stdout
            2 => ['pipe', 'w'],  // stderr
        ];

        $process = proc_open('bash ' . escapeshellarg($scriptPath), $descriptorspec, $pipes);

        if (is_resource($process)) {
            // Close stdin
            fclose($pipes[0]);

            // Read output line by line and display it
            $stdout = $pipes[1];
            $stderr = $pipes[2];

            // Set streams to non-blocking
            stream_set_blocking($stdout, false);
            stream_set_blocking($stderr, false);

            $pidFile = self::PID_FILE;
            $startTime = time();
            $timeout = 300; // 5 minutes timeout

            while (true) {
                $read = [$stdout, $stderr];
                $write = null;
                $except = null;

                if (stream_select($read, $write, $except, 1) > 0) {
                    foreach ($read as $stream) {
                        $line = fgets($stream);
                        if ($line !== false) {
                            // Display the line (strip color codes for CLI compatibility)
                            echo $line;
                            if (function_exists('ob_flush')) {
                                ob_flush();
                                flush();
                            }
                        }
                    }
                }

                // Check if process is still running
                $status = proc_get_status($process);
                if (!$status['running']) {
                    break;
                }

                // Check if PID file exists (tunnel started)
                if (file_exists($pidFile)) {
                    // Keep reading output for a bit more to show auth URL
                    // Code tunnel will output the auth URL shortly after starting
                    Output::line();
                    Output::line('Tunnel process started. Waiting for authentication URL...');
                    Output::line('Keep watching the output above for the GitHub/Microsoft auth URL!');
                    Output::line();

                    // Continue reading for up to 30 more seconds to catch auth URL
                    $authWaitStart = time();
                    $authTimeout = 30;

                    while ((time() - $authWaitStart) < $authTimeout) {
                        if (stream_select($read, $write, $except, 1) > 0) {
                            foreach ($read as $stream) {
                                $line = fgets($stream);
                                if ($line !== false) {
                                    echo $line;
                                    if (function_exists('ob_flush')) {
                                        ob_flush();
                                        flush();
                                    }
                                }
                            }
                        }

                        // Check if process finished
                        $status = proc_get_status($process);
                        if (!$status['running']) {
                            break 2;
                        }
                    }

                    break;
                }

                // Timeout check
                if ((time() - $startTime) > $timeout) {
                    Output::line();
                    Output::line('Timeout waiting for tunnel to start');
                    proc_terminate($process);
                    break;
                }
            }

            // Close pipes
            fclose($stdout);
            fclose($stderr);
            proc_close($process);

            // Show final status
            Output::line();
            if (self::isRunning()) {
                $pid = self::getPid();
                Output::line('Developer server is running!');
                Output::line('PID: ' . $pid);
                Output::line('Logs: ' . self::LOG_FILE);
                Output::line();
                Output::line('The tunnel is running in the background.');
                Output::line('If you didn\'t see the auth URL above, check the logs:');
                Output::line('  tail -f ' . self::LOG_FILE);
            } else {
                Output::line('Tunnel may still be starting. Check logs:');
                Output::line('  tail -f ' . self::LOG_FILE);
            }
        } else {
            // Fallback: run in background if proc_open fails
            Output::line('Running in background mode...');
            exec('bash ' . escapeshellarg($scriptPath) . ' > /dev/null 2>&1 &', $output, $returnVar);
            sleep(3);
        }

        // Wait a moment for the process to start
        sleep(3);

        if (self::isRunning()) {
            $pid = self::getPid();
            Output::line();
            Output::line('Developer server started successfully!');
            Output::line('PID: ' . $pid);
            Output::line('Logs: ' . self::LOG_FILE);
            Output::line();
            Output::line('VS Code Tunnel is running in the background.');
            Output::line('Check the logs for authentication URL.');
        } else {
            Output::line();
            throw new CliException('Failed to start developer server, see ' . self::LOG_FILE);
        }
    }

    private static function stopServer(): void
    {
        if (!self::isRunning()) {
            Output::line('Developer server is not running');

            return;
        }

        $pid = self::getPid();
        Output::line('Stopping Developer Server...');

        // Kill the process
        $killed = false;
        if ($pid && function_exists('posix_kill') && posix_kill((int) $pid, SIGTERM)) {
            // Wait a moment for graceful shutdown
            sleep(2);

            // If still running, force kill
            if (self::isRunning()) {
                if (function_exists('posix_kill')) {
                    posix_kill((int) $pid, SIGKILL);
                } else {
                    exec('kill -9 ' . escapeshellarg($pid), $output, $returnVar);
                }
                sleep(1);
            }

            $killed = !self::isRunning();
        } else {
            // Try to kill by process name or PID
            if ($pid) {
                exec('kill -TERM ' . escapeshellarg($pid) . ' 2>/dev/null', $output, $returnVar);
                sleep(2);
                if (self::isRunning()) {
                    exec('kill -9 ' . escapeshellarg($pid) . ' 2>/dev/null', $output, $returnVar);
                    sleep(1);
                }
            } else {
                exec('pkill -f "code tunnel" 2>/dev/null', $output, $returnVar);
                sleep(1);
            }
            $killed = !self::isRunning();
        }

        if ($killed) {
            // Clean up PID file
            if (file_exists(self::PID_FILE)) {
                unlink(self::PID_FILE);
            }

            // Also disable developer mode setting
            $backendDir = dirname(__DIR__, 3);
            if (file_exists($backendDir . '/cli')) {
                exec('cd ' . escapeshellarg($backendDir) . ' && php cli saas setsetting app_developer_mode false > /dev/null 2>&1');
            }

            Output::line('Developer server stopped successfully');
        } else {
            throw new CliException('Failed to stop developer server, you may need to end process ' . $pid . ' yourself');
        }
    }

    private static function checkStatus(): void
    {
        Output::line('Developer Server Status');

        if (self::isRunning()) {
            $pid = self::getPid();
            Output::line('Status: Running');
            Output::line('PID: ' . $pid);

            // Check if process is actually running
            $isActive = false;
            if ($pid) {
                if (function_exists('posix_kill')) {
                    $isActive = posix_kill((int) $pid, 0);
                } else {
                    // Alternative check using ps
                    exec('ps -p ' . escapeshellarg($pid) . ' > /dev/null 2>&1', $output, $returnVar);
                    $isActive = ($returnVar === 0);
                }
            }

            if ($isActive) {
                Output::line('Process: Active');
            } else {
                Output::line('Process: Not found (stale PID file)');
            }

            if (file_exists(self::LOG_FILE)) {
                $logSize = filesize(self::LOG_FILE);
                Output::line('Log file: ' . self::LOG_FILE . ' (' . self::formatBytes($logSize) . ')');
            }

            // Extract and display tunnel information
            self::displayTunnelInfo();
        } else {
            Output::line('Status: Stopped');
        }

        Output::line();
        Output::line('Use featherpanel developer start to start the server');
        Output::line('Use featherpanel developer logs to view logs');
    }

    private static function displayTunnelInfo(): void
    {
        $tunnelName = null;
        $tunnelUrl = null;
        $authCode = null;
        $authUrl = null;

        // Try to read from info file first
        if (file_exists(self::TUNNEL_INFO_FILE)) {
            $info = file_get_contents(self::TUNNEL_INFO_FILE);
            if ($info) {
                $lines = explode("\n", $info);
                foreach ($lines as $line) {
                    if (strpos($line, 'TUNNEL_NAME=') === 0) {
                        $tunnelName = trim(substr($line, 12));
                    } elseif (strpos($line, 'TUNNEL_URL=') === 0) {
                        $tunnelUrl = trim(substr($line, 11));
                    }
                }
            }
        }

        // If not in info file, try to extract from logs
        if (!$tunnelName && file_exists(self::LOG_FILE)) {
            $logContent = file_get_contents(self::LOG_FILE);

            // Extract tunnel name (e.g., "Creating tunnel with the name: d03fded1d09c")
            if (preg_match('/Creating tunnel with the name:\s*([a-zA-Z0-9\-]+)/', $logContent, $matches)) {
                $tunnelName = $matches[1];
            } elseif (preg_match('/tunnel\/([a-zA-Z0-9\-]+)\//', $logContent, $matches)) {
                $tunnelName = $matches[1];
            }

            // Extract tunnel URL
            if (preg_match('/https:\/\/vscode\.dev\/tunnel\/([a-zA-Z0-9\-]+)\/([^\s]+)/', $logContent, $matches)) {
                $tunnelUrl = $matches[0];
                if (!$tunnelName) {
                    $tunnelName = $matches[1];
                }
            }

            // Extract auth code and URL
            if (preg_match('/use code ([A-Z0-9\-]+)/', $logContent, $matches)) {
                $authCode = $matches[1];
            }
            if (preg_match('/(https:\/\/[^\s]+login[^\s]+device[^\s]+)/', $logContent, $matches)) {
                $authUrl = $matches[1];
            }
        }

        // Display tunnel information
        if ($tunnelName || $tunnelUrl) {
            Output::line();
            Output::line('Tunnel Information:');

            if ($tunnelUrl) {
                Output::line('Tunnel URL: ' . $tunnelUrl);
                Output::line('Open this link in your browser to access VS Code remotely!');
            } elseif ($tunnelName) {
                $tunnelUrl = 'https://vscode.dev/tunnel/' . $tunnelName . '/var/www/html';
                Output::line('Tunnel Name: ' . $tunnelName);
                Output::line('Tunnel URL: ' . $tunnelUrl);
                Output::line('Open this link in your browser to access VS Code remotely!');
            }

            // Save for future reference
            if ($tunnelName && !file_exists(self::TUNNEL_INFO_FILE)) {
                $info = "TUNNEL_NAME=$tunnelName\n";
                if ($tunnelUrl) {
                    $info .= "TUNNEL_URL=$tunnelUrl\n";
                }
                file_put_contents(self::TUNNEL_INFO_FILE, $info);
            }
        } elseif ($authCode || $authUrl) {
            Output::line();
            Output::line('Authentication Required:');
            if ($authUrl) {
                Output::line('Visit: ' . $authUrl);
            }
            if ($authCode) {
                Output::line('Enter code: ' . $authCode);
            }
            Output::line('After authentication, the tunnel URL will appear here.');
        } else {
            Output::line();
            Output::line('Tunnel is starting... Check logs for authentication URL.');
            Output::line('Run: tail -f ' . self::LOG_FILE);
        }
    }

    private static function showLogs(Arguments $args): void
    {
        $lines = ctype_digit($args->positional(0) ?? '') ? max(1, (int) $args->positional(0)) : 50;
        if (!file_exists(self::LOG_FILE)) {
            throw new CliException('There is no log yet, the tunnel has not been started');
        }

        Output::line('VS Code Tunnel Logs (last ' . $lines . ' lines)');
        Output::line();

        $logContent = shell_exec('tail -n ' . escapeshellarg($lines) . ' ' . escapeshellarg(self::LOG_FILE));
        if ($logContent) {
            Output::log(explode("\n", rtrim($logContent)));
        } else {
            Output::line('Log file is empty');
        }

        Output::line();
        Output::line('Full log file: ' . self::LOG_FILE);
    }

    private static function isRunning(): bool
    {
        if (!file_exists(self::PID_FILE)) {
            return false;
        }

        $pid = self::getPid();
        if (!$pid) {
            return false;
        }

        // Check if process is actually running
        if (function_exists('posix_kill')) {
            return posix_kill((int) $pid, 0);
        }

        // Alternative check using ps
        exec('ps -p ' . escapeshellarg($pid) . ' > /dev/null 2>&1', $output, $returnVar);

        return $returnVar === 0;
    }

    private static function getPid(): ?string
    {
        if (!file_exists(self::PID_FILE)) {
            return null;
        }

        $pid = trim(file_get_contents(self::PID_FILE));
        if (empty($pid) || !is_numeric($pid)) {
            return null;
        }

        return $pid;
    }

    private static function formatBytes(int $bytes, int $precision = 2): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];

        for ($i = 0; $bytes > 1024 && $i < count($units) - 1; ++$i) {
            $bytes /= 1024;
        }

        return round($bytes, $precision) . ' ' . $units[$i];
    }

    private static function isInDockerContainer(): bool
    {
        $cwd = getcwd();

        // Check if we're in /var/www/html (Docker container path)
        if (strpos($cwd, '/var/www/html') === 0) {
            return true;
        }

        // Also check if the expected backend directory structure exists
        // In Docker, the backend files are at /var/www/html
        if (is_dir('/var/www/html') && file_exists('/var/www/html/cli')) {
            // If we're running from a path that resolves to /var/www/html, allow it
            $realPath = realpath('/var/www/html');
            $currentRealPath = realpath($cwd);
            if ($realPath && $currentRealPath && strpos($currentRealPath, $realPath) === 0) {
                return true;
            }
        }

        return false;
    }
}

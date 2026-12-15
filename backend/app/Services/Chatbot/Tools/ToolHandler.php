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

namespace App\Services\Chatbot\Tools;

use App\App;
use App\Chat\Server;
use App\Helpers\UserIgnoredFiles;
use App\Services\Chatbot\Tools\Vds\GetVdsStatusTool;
use App\Services\Chatbot\Tools\Vds\GetVdsBackupsTool;
use App\Services\Chatbot\Tools\Vds\GetVdsDetailsTool;
use App\Services\Chatbot\Tools\Vds\GetVdsSubusersTool;
use App\Services\Chatbot\Tools\Vds\VdsPowerActionTool;
use App\Services\Chatbot\Tools\Vds\CreateVdsBackupTool;
use App\Services\Chatbot\Tools\Vds\DeleteVdsBackupTool;
use App\Services\Chatbot\Tools\Vds\GetVdsActivitiesTool;
use App\Services\Chatbot\Tools\Vds\GetVdsNetworkingTool;
use App\Services\Chatbot\Tools\Vds\RestoreVdsBackupTool;

/**
 * Tool handler for executing AI-requested tools/functions.
 */
class ToolHandler
{
    /** Tools that read, list or change server files. */
    public const FILE_TOOLS = [
        'get_files',
        'get_file_content',
        'write_file',
        'copy_files',
        'rename_file',
        'delete_files',
        'create_directory',
        'compress_files',
        'decompress_archive',
        'pull_file',
    ];

    private $app;
    private $tools = [];
    private bool $includeDashboardTools;

    public function __construct(bool $includeDashboardTools = false)
    {
        $this->app = App::getInstance(true);
        $this->includeDashboardTools = $includeDashboardTools;
        $this->registerTools();
    }

    /**
     * Parse tool calls from AI response.
     * Format: TOOL_CALL: tool_name {"param1": "value1", "param2": "value2"}.
     *
     * @param string $response AI response text
     *
     * @return array Array of tool calls [['tool' => 'name', 'params' => [...]], ...]
     */
    public function parseToolCalls(string $response): array
    {
        $toolCalls = [];
        // Find all TOOL_CALL: tool_name patterns
        $pattern = '/TOOL_CALL:\s*(\w+)\s*(\{)/s';
        $offset = 0;

        while (preg_match($pattern, $response, $matches, PREG_OFFSET_CAPTURE, $offset)) {
            $toolName = trim($matches[1][0]);
            $bracePos = $matches[2][1];

            // Find the matching closing brace
            $depth = 0;
            $jsonStart = $bracePos;
            $jsonEnd = $jsonStart;

            for ($i = $bracePos; $i < strlen($response); ++$i) {
                $char = $response[$i];
                if ($char === '{') {
                    ++$depth;
                } elseif ($char === '}') {
                    --$depth;
                    if ($depth === 0) {
                        $jsonEnd = $i + 1;
                        break;
                    }
                }
            }

            if ($depth === 0) {
                $paramsJson = substr($response, $jsonStart, $jsonEnd - $jsonStart);

                // Try to parse JSON parameters
                $params = [];
                if (!empty($paramsJson)) {
                    $decoded = json_decode($paramsJson, true);
                    if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                        $params = $decoded;
                    } else {
                        // Log JSON parsing error for debugging
                        $this->app->getLogger()->warning("Failed to parse tool call JSON for {$toolName}: " . json_last_error_msg() . ' | JSON: ' . substr($paramsJson, 0, 200));
                    }
                }

                $toolCalls[] = [
                    'tool' => $toolName,
                    'params' => $params,
                ];

                $offset = $jsonEnd;
            } else {
                // Unmatched braces, skip this match
                $offset = $bracePos + 1;
            }
        }

        return $toolCalls;
    }

    /**
     * Execute a tool call.
     *
     * @param string $toolName Tool name
     * @param array $params Tool parameters
     * @param array $user Current user data
     * @param array $pageContext Page context
     *
     * @return array Tool execution result ['success' => bool, 'data' => mixed, 'error' => string|null]
     */
    public function executeTool(string $toolName, array $params, array $user, array $pageContext = []): array
    {
        if (!isset($this->tools[$toolName])) {
            return [
                'success' => false,
                'data' => null,
                'error' => "Unknown tool: {$toolName}",
            ];
        }

        if (in_array($toolName, self::FILE_TOOLS, true) && self::hasHiddenFiles($params, $user, $pageContext)) {
            // The file tools do not filter hidden paths, so they are off for subusers with hidden files.
            return [
                'success' => false,
                'data' => null,
                'error' => 'Some files on this server are hidden from you, so the assistant cannot work with its files. Use the file manager instead.',
            ];
        }

        try {
            $tool = $this->tools[$toolName];
            $result = $tool->execute($params, $user, $pageContext);

            return [
                'success' => true,
                'data' => $result,
                'error' => null,
            ];
        } catch (\Exception $e) {
            $this->app->getLogger()->error("Tool execution error for {$toolName}: " . $e->getMessage());

            return [
                'success' => false,
                'data' => null,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Whether the user has hidden file patterns on the server a file tool would act on.
     *
     * Resolves the server the same way the file tools do: server_uuid / server_name as a UUID
     * or short UUID, else the server page in context. A name search only covers servers the
     * user owns, and owners never have hidden files.
     */
    public static function hasHiddenFiles(array $params, array $user, array $pageContext = []): bool
    {
        $userId = (int) ($user['id'] ?? 0);
        $identifier = $params['server_uuid'] ?? $params['server_name'] ?? null;
        $server = null;
        if (is_string($identifier) && $identifier !== '') {
            $server = Server::getServerByUuid($identifier) ?: Server::getServerByUuidShort($identifier);
        } elseif (!$identifier && isset($pageContext['server']['uuidShort']) && is_string($pageContext['server']['uuidShort'])) {
            $server = Server::getServerByUuidShort($pageContext['server']['uuidShort']);
        }
        if (!is_array($server) || $userId <= 0) {
            return false;
        }

        return UserIgnoredFiles::forUser($userId, (int) $server['id']) !== [];
    }

    /**
     * Remove tool calls from response text.
     *
     * @param string $response Response text
     *
     * @return string Response without tool calls
     */
    public function removeToolCalls(string $response): string
    {
        $pattern = '/TOOL_CALL:\s*\w+\s*\{[^}]*\}|TOOL_CALL:\s*[^\n]+/s';

        return preg_replace($pattern, '', $response);
    }

    public function hasMalformedToolCall(string $response): bool
    {
        return str_contains($response, 'TOOL_CALL:') && empty($this->parseToolCalls($response));
    }

    /**
     * Format tool result for AI context.
     *
     * @param string $toolName Tool name
     * @param array $result Tool execution result
     *
     * @return string Formatted result string
     */
    public function formatToolResult(string $toolName, array $result): string
    {
        if (!$result['success']) {
            $error = $result['error'] ?? 'Unknown error';

            return "❌ Tool {$toolName} failed: {$error}";
        }

        $data = $result['data'];
        if (is_string($data)) {
            return $data;
        }

        if (is_array($data)) {
            if ($toolName === 'create_database' && ($data['success'] ?? false)) {
                return $this->formatCreatedDatabaseResult($data);
            }

            // Format action results in a more natural way
            if (isset($data['action_type'])) {
                $formatted = "✅ Action completed successfully!\n\n";

                // Add success message if available
                if (isset($data['message'])) {
                    $formatted .= "Result: {$data['message']}\n\n";
                }

                // Add relevant details based on action type
                switch ($data['action_type']) {
                    case 'create_backup':
                        if (isset($data['backup_name'])) {
                            $formatted .= "Backup Name: {$data['backup_name']}\n";
                        }
                        if (isset($data['backup_uuid'])) {
                            $formatted .= "Backup UUID: {$data['backup_uuid']}\n";
                        }
                        if (isset($data['backup_id'])) {
                            $formatted .= "Backup ID: {$data['backup_id']}\n";
                        }
                        if (isset($data['server_name'])) {
                            $formatted .= "Server: {$data['server_name']}\n";
                        }
                        $formatted .= "\nThe backup has been initiated and is running in the background. You can check its status on the backups page.";
                        break;

                    case 'create_schedule':
                        if (isset($data['schedule_name'])) {
                            $formatted .= "Schedule Name: {$data['schedule_name']}\n";
                        }
                        if (isset($data['cron_expression'])) {
                            $formatted .= "Cron Expression: {$data['cron_expression']}\n";
                        }
                        if (isset($data['next_run_at'])) {
                            $formatted .= "Next Run: {$data['next_run_at']}\n";
                        }
                        if (isset($data['server_name'])) {
                            $formatted .= "Server: {$data['server_name']}\n";
                        }
                        if (isset($data['tasks_created']) && $data['tasks_created'] > 0) {
                            $formatted .= "Tasks Created: {$data['tasks_created']}\n";
                            if (isset($data['tasks']) && is_array($data['tasks'])) {
                                foreach ($data['tasks'] as $task) {
                                    $formatted .= "  - Task #{$task['sequence_id']}: {$task['action']}\n";
                                }
                            }
                        } else {
                            $formatted .= "\n⚠️ Warning: No tasks were created. The schedule will not execute anything until tasks are added.";
                        }
                        $formatted .= "\nThe schedule has been created and is " . (isset($data['is_active']) && $data['is_active'] ? 'active' : 'inactive') . '.';
                        break;

                    case 'server_power':
                        if (isset($data['action_past'])) {
                            $formatted .= "Action: {$data['action_past']}\n";
                        }
                        if (isset($data['server_name'])) {
                            $formatted .= "Server: {$data['server_name']}\n";
                        }
                        $formatted .= "\nThe server power action has been executed successfully.";
                        break;

                    case 'create_database':
                        if (isset($data['database_name'])) {
                            $formatted .= "Database Name: {$data['database_name']}\n";
                        }
                        if (isset($data['username'])) {
                            $formatted .= "Username: {$data['username']}\n";
                        }
                        if (isset($data['password'])) {
                            $formatted .= "Password: {$data['password']}\n";
                        }
                        if (isset($data['database_host'])) {
                            $formatted .= "Host: {$data['database_host']}:{$data['database_port']}\n";
                        }
                        $formatted .= "\nThe database has been created successfully.";
                        break;

                    case 'delete_schedule':
                        if (isset($data['schedule_name'])) {
                            $formatted .= "Schedule Name: {$data['schedule_name']}\n";
                        }
                        if (isset($data['server_name'])) {
                            $formatted .= "Server: {$data['server_name']}\n";
                        }
                        $formatted .= "\nThe schedule has been deleted successfully.";
                        break;

                    case 'update_schedule':
                        if (isset($data['schedule_name'])) {
                            $formatted .= "Schedule Name: {$data['schedule_name']}\n";
                        }
                        if (isset($data['cron_expression'])) {
                            $formatted .= "Cron Expression: {$data['cron_expression']}\n";
                        }
                        if (isset($data['next_run_at'])) {
                            $formatted .= "Next Run: {$data['next_run_at']}\n";
                        }
                        if (isset($data['is_active'])) {
                            $formatted .= 'Status: ' . ($data['is_active'] ? 'Active' : 'Inactive') . "\n";
                        }
                        if (isset($data['server_name'])) {
                            $formatted .= "Server: {$data['server_name']}\n";
                        }
                        $formatted .= "\nThe schedule has been updated successfully.";
                        break;

                    case 'delete_database':
                        if (isset($data['database_name'])) {
                            $formatted .= "Database Name: {$data['database_name']}\n";
                        }
                        if (isset($data['username'])) {
                            $formatted .= "Username: {$data['username']}\n";
                        }
                        if (isset($data['server_name'])) {
                            $formatted .= "Server: {$data['server_name']}\n";
                        }
                        $formatted .= "\nThe database has been deleted successfully.";
                        break;

                    case 'update_database':
                        if (isset($data['database_name'])) {
                            $formatted .= "Database Name: {$data['database_name']}\n";
                        }
                        if (isset($data['username'])) {
                            $formatted .= "Username: {$data['username']}\n";
                        }
                        if (isset($data['server_name'])) {
                            $formatted .= "Server: {$data['server_name']}\n";
                        }
                        $formatted .= "\nThe database has been updated successfully.";
                        break;

                    case 'delete_backup':
                        if (isset($data['backup_name'])) {
                            $formatted .= "Backup Name: {$data['backup_name']}\n";
                        }
                        if (isset($data['backup_uuid'])) {
                            $formatted .= "Backup UUID: {$data['backup_uuid']}\n";
                        }
                        if (isset($data['server_name'])) {
                            $formatted .= "Server: {$data['server_name']}\n";
                        }
                        $formatted .= "\nThe backup has been deleted successfully.";
                        break;

                    case 'create_subdomain':
                        if (isset($data['subdomain'])) {
                            $formatted .= "Subdomain: {$data['subdomain']}\n";
                        }
                        if (isset($data['domain'])) {
                            $formatted .= "Domain: {$data['domain']}\n";
                        }
                        if (isset($data['fqdn'])) {
                            $formatted .= "FQDN: {$data['fqdn']}\n";
                        }
                        if (isset($data['server_name'])) {
                            $formatted .= "Server: {$data['server_name']}\n";
                        }
                        $formatted .= "\nThe subdomain has been created successfully.";
                        break;

                    case 'delete_subdomain':
                        if (isset($data['subdomain'])) {
                            $formatted .= "Subdomain: {$data['subdomain']}\n";
                        }
                        if (isset($data['domain'])) {
                            $formatted .= "Domain: {$data['domain']}\n";
                        }
                        if (isset($data['fqdn'])) {
                            $formatted .= "FQDN: {$data['fqdn']}\n";
                        }
                        if (isset($data['server_name'])) {
                            $formatted .= "Server: {$data['server_name']}\n";
                        }
                        $formatted .= "\nThe subdomain has been deleted successfully.";
                        break;

                    case 'delete_allocation':
                    case 'set_primary_allocation':
                    case 'auto_allocate':
                        if (isset($data['allocation_ip'])) {
                            $port = $data['allocation_port'] ?? '';
                            $formatted .= "Allocation: {$data['allocation_ip']}:{$port}\n";
                        }
                        if (isset($data['server_name'])) {
                            $formatted .= "Server: {$data['server_name']}\n";
                        }
                        $actionText = $data['action_type'] === 'delete_allocation' ? 'removed' : ($data['action_type'] === 'set_primary_allocation' ? 'set as primary' : 'assigned');
                        $formatted .= "\nThe allocation has been {$actionText} successfully.";
                        break;

                    case 'create_task':
                    case 'update_task':
                    case 'delete_task':
                        if (isset($data['action'])) {
                            $formatted .= "Task Action: {$data['action']}\n";
                        }
                        if (isset($data['sequence_id'])) {
                            $formatted .= "Sequence: #{$data['sequence_id']}\n";
                        }
                        if (isset($data['schedule_name'])) {
                            $formatted .= "Schedule: {$data['schedule_name']}\n";
                        }
                        if (isset($data['server_name'])) {
                            $formatted .= "Server: {$data['server_name']}\n";
                        }
                        $actionText = $data['action_type'] === 'create_task' ? 'created' : ($data['action_type'] === 'update_task' ? 'updated' : 'deleted');
                        $formatted .= "\nThe task has been {$actionText} successfully.";
                        break;

                    case 'update_server':
                        if (isset($data['server_name'])) {
                            $formatted .= "Server Name: {$data['server_name']}\n";
                        }
                        if (isset($data['updated_fields']) && is_array($data['updated_fields'])) {
                            $formatted .= 'Updated Fields: ' . implode(', ', $data['updated_fields']) . "\n";
                        }
                        $formatted .= "\nThe server has been updated successfully.";
                        break;

                    case 'write_file':
                        if (isset($data['path'])) {
                            $formatted .= "File Path: {$data['path']}\n";
                        }
                        if (isset($data['content_length'])) {
                            $formatted .= "Content Length: {$data['content_length']} bytes\n";
                        }
                        if (isset($data['server_name'])) {
                            $formatted .= "Server: {$data['server_name']}\n";
                        }
                        $formatted .= "\nThe file has been written successfully.";
                        break;

                    case 'create_directory':
                        if (isset($data['directory_name'])) {
                            $formatted .= "Directory Name: {$data['directory_name']}\n";
                        }
                        if (isset($data['full_path'])) {
                            $formatted .= "Full Path: {$data['full_path']}\n";
                        }
                        if (isset($data['server_name'])) {
                            $formatted .= "Server: {$data['server_name']}\n";
                        }
                        $formatted .= "\nThe directory has been created successfully.";
                        break;

                    case 'delete_files':
                        if (isset($data['file_count'])) {
                            $formatted .= "Files Deleted: {$data['file_count']}\n";
                        }
                        if (isset($data['root'])) {
                            $formatted .= "Location: {$data['root']}\n";
                        }
                        if (isset($data['server_name'])) {
                            $formatted .= "Server: {$data['server_name']}\n";
                        }
                        $formatted .= "\nThe files have been deleted successfully.";
                        break;

                    case 'rename_file':
                        if (isset($data['file_count'])) {
                            $formatted .= "Files Renamed: {$data['file_count']}\n";
                        }
                        if (isset($data['server_name'])) {
                            $formatted .= "Server: {$data['server_name']}\n";
                        }
                        $formatted .= "\nThe files have been renamed successfully.";
                        break;

                    case 'copy_files':
                        if (isset($data['file_count'])) {
                            $formatted .= "Files Copied: {$data['file_count']}\n";
                        }
                        if (isset($data['location'])) {
                            $formatted .= "Destination: {$data['location']}\n";
                        }
                        if (isset($data['server_name'])) {
                            $formatted .= "Server: {$data['server_name']}\n";
                        }
                        $formatted .= "\nThe files have been copied successfully.";
                        break;

                    case 'compress_files':
                        if (isset($data['file_count'])) {
                            $formatted .= "Files Compressed: {$data['file_count']}\n";
                        }
                        if (isset($data['extension'])) {
                            $formatted .= "Archive Type: {$data['extension']}\n";
                        }
                        if (isset($data['server_name'])) {
                            $formatted .= "Server: {$data['server_name']}\n";
                        }
                        $formatted .= "\nThe files have been compressed successfully.";
                        break;

                    case 'decompress_archive':
                        if (isset($data['file'])) {
                            $formatted .= "Archive: {$data['file']}\n";
                        }
                        if (isset($data['root'])) {
                            $formatted .= "Extracted To: {$data['root']}\n";
                        }
                        if (isset($data['server_name'])) {
                            $formatted .= "Server: {$data['server_name']}\n";
                        }
                        $formatted .= "\nThe archive has been decompressed successfully.";
                        break;

                    case 'pull_file':
                        if (isset($data['url'])) {
                            $formatted .= "URL: {$data['url']}\n";
                        }
                        if (isset($data['root'])) {
                            $formatted .= "Destination: {$data['root']}\n";
                        }
                        if (isset($data['file_name'])) {
                            $formatted .= "Filename: {$data['file_name']}\n";
                        }
                        if (isset($data['foreground']) && $data['foreground']) {
                            $formatted .= "Status: Completed\n";
                        } else {
                            $formatted .= "Status: Downloading in background\n";
                        }
                        if (isset($data['server_name'])) {
                            $formatted .= "Server: {$data['server_name']}\n";
                        }
                        $formatted .= "\nThe file download has been initiated successfully.";
                        break;

                    default:
                        // For other action types, include all relevant data
                        $formatted .= "Details:\n";
                        foreach ($data as $key => $value) {
                            if ($key !== 'action_type' && $key !== 'message' && $key !== 'success') {
                                if (is_scalar($value)) {
                                    $formatted .= "- {$key}: {$value}\n";
                                }
                            }
                        }
                }

                return $formatted;
            }

            // For non-action results, format as JSON but more readable
            return json_encode($data, JSON_PRETTY_PRINT);
        }

        return (string) $data;
    }

    /**
     * Get list of available tools with descriptions.
     *
     * @return array Array of tool descriptions
     */
    public function getAvailableTools(): array
    {
        $tools = [];
        foreach ($this->tools as $name => $tool) {
            $tools[$name] = [
                'name' => $name,
                'description' => $tool->getDescription(),
                'parameters' => $tool->getParameters(),
            ];
        }

        return $tools;
    }

    private function formatCreatedDatabaseResult(array $data): string
    {
        $formatted = "Database created successfully.\n\n";

        if (isset($data['database_name'])) {
            $formatted .= "Database Name: {$data['database_name']}\n";
        }
        if (isset($data['username'])) {
            $formatted .= "Username: {$data['username']}\n";
        }
        if (isset($data['password'])) {
            $formatted .= "Password: {$data['password']}\n";
        }
        if (isset($data['database_host'])) {
            $port = $data['database_port'] ?? '';
            $formatted .= "Host: {$data['database_host']}" . ($port !== '' ? ":{$port}" : '') . "\n";
        }
        if (isset($data['database_type'])) {
            $formatted .= "Type: {$data['database_type']}\n";
        }

        return trim($formatted);
    }

    /**
     * Register all available tools.
     */
    private function registerTools(): void
    {
        $this->tools = [
            'get_server_activities' => new GetServerActivitiesTool(),
            'get_database_credentials' => new GetDatabaseCredentialsTool(),
            'create_database' => new CreateDatabaseTool(),
            'get_server_status' => new GetServerStatusTool(),
            'get_server_schedules' => new GetServerSchedulesTool(),
            'get_server_backups' => new GetServerBackupsTool(),
            'create_backup' => new CreateBackupTool(),
            'create_schedule' => new CreateScheduleTool(),
            'server_power_action' => new ServerPowerActionTool(),
            'delete_schedule' => new DeleteScheduleTool(),
            'update_schedule' => new UpdateScheduleTool(),
            'delete_database' => new DeleteDatabaseTool(),
            'update_database' => new UpdateDatabaseTool(),
            'delete_backup' => new DeleteBackupTool(),
            'get_subdomains' => new GetSubdomainsTool(),
            'create_subdomain' => new CreateSubdomainTool(),
            'delete_subdomain' => new DeleteSubdomainTool(),
            'get_server_allocations' => new GetServerAllocationsTool(),
            'get_server_subusers' => new GetServerSubusersTool(),
            'get_server_firewall_rules' => new GetServerFirewallRulesTool(),
            'get_server_proxies' => new GetServerProxiesTool(),
            'get_server_imports' => new GetServerImportsTool(),
            'get_server_startup' => new GetServerStartupTool(),
            'delete_allocation' => new DeleteAllocationTool(),
            'set_primary_allocation' => new SetPrimaryAllocationTool(),
            'auto_allocate' => new AutoAllocateTool(),
            'get_schedule_tasks' => new GetScheduleTasksTool(),
            'create_task' => new CreateTaskTool(),
            'update_task' => new UpdateTaskTool(),
            'delete_task' => new DeleteTaskTool(),
            'get_server_details' => new GetServerDetailsTool(),
            'update_server' => new UpdateServerTool(),
            'get_files' => new GetFilesTool(),
            'get_file_content' => new GetFileContentTool(),
            'write_file' => new WriteFileTool(),
            'create_directory' => new CreateDirectoryTool(),
            'delete_files' => new DeleteFilesTool(),
            'rename_file' => new RenameFileTool(),
            'copy_files' => new CopyFilesTool(),
            'compress_files' => new CompressFilesTool(),
            'decompress_archive' => new DecompressArchiveTool(),
            'pull_file' => new PullFileTool(),
        ];

        if ($this->includeDashboardTools) {
            $this->tools += [
                'get_vds_details' => new GetVdsDetailsTool(),
                'get_vds_status' => new GetVdsStatusTool(),
                'vds_power_action' => new VdsPowerActionTool(),
                'get_vds_backups' => new GetVdsBackupsTool(),
                'get_vds_activities' => new GetVdsActivitiesTool(),
                'create_vds_backup' => new CreateVdsBackupTool(),
                'delete_vds_backup' => new DeleteVdsBackupTool(),
                'restore_vds_backup' => new RestoreVdsBackupTool(),
                'get_vds_networking' => new GetVdsNetworkingTool(),
                'get_vds_subusers' => new GetVdsSubusersTool(),
                'search_knowledgebase' => new SearchKnowledgebaseTool(),
                'get_knowledgebase_article' => new GetKnowledgebaseArticleTool(),
                'list_knowledgebase_categories' => new ListKnowledgebaseCategoriesTool(),
            ];
        }
    }
}

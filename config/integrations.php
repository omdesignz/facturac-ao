<?php

return [
    'enabled' => (bool) env('EXTERNAL_READ_INTEGRATIONS_ENABLED', false),
    'commands_enabled' => (bool) env('EXTERNAL_COMMAND_INTEGRATIONS_ENABLED', false),
    'agents_enabled' => (bool) env('MCP_CONNECTIONS_ENABLED', true),
    'cache_store' => 'database',
];

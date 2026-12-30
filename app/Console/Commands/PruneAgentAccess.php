<?php

namespace App\Console\Commands;

use App\Models\AgentClient;
use App\Models\AgentConnection;
use App\Models\AgentTask;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('agents:prune')]
#[Description('Clear expired agent proposals, credentials and abandoned registrations')]
final class PruneAgentAccess extends Command
{
    public function handle(): int
    {
        $now = now();
        AgentTask::query()->where('state', 'pending')->where('expires_at', '<=', $now)
            ->update(['payload' => null, 'state' => 'expired', 'decided_at' => $now]);
        DB::table('agent_credentials')->where('expires_at', '<=', $now)->delete();
        AgentConnection::query()->whereNull('connected_at')->where('created_at', '<', $now->copy()->subHour())->delete();
        AgentClient::query()->whereNull('metadata_url')->where('created_at', '<', $now->copy()->subDays(30))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('agent_connections')
                ->whereColumn('agent_connections.agent_client_id', 'agent_clients.id'))->delete();

        return self::SUCCESS;
    }
}

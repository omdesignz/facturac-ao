<?php

namespace App\Http\Controllers;

use App\AgentAbility;
use App\Fiscal\Agents\AgentAccess;
use App\Fiscal\Agents\AgentAuthorization;
use App\Fiscal\IntegrationManagementContext;
use App\Http\Requests\ApproveAgentRequest;
use App\Models\AgentClient;
use App\Models\AgentConnection;
use App\Models\LegalEntity;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use GuzzleHttp\Psr7\Response as OAuthResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use League\OAuth2\Server\Exception\OAuthServerException;
use Symfony\Component\HttpFoundation\Response;

final class AgentConsentController extends Controller
{
    public function show(Request $request, AgentAuthorization $oauth): Response
    {
        abort_unless(AgentAuthorization::ready($request), 404);
        $workspace = $request->attributes->get('currentWorkspace');
        abort_unless($workspace instanceof Workspace, 403);
        $actor = IntegrationManagementContext::resolve($request, $workspace->id)->authorize();
        $params = $request->query();
        if (! AgentAuthorization::singleParameters((string) $request->server->get('QUERY_STRING'))) {
            return $this->invalid();
        }
        try {
            $authorization = $oauth->challenge($params);
        } catch (OAuthServerException) {
            return $this->invalid();
        }
        $company = $workspace->legalEntities()->oldest('id')->first();
        $client = $authorization->getClient();
        abort_unless($client instanceof AgentClient, 400);
        $nonce = Str::random(48);
        $request->session()->put('agent_challenge', [
            'nonce' => $nonce, 'params' => $params, 'until' => time() + 300,
            'actor' => $actor->id, 'workspace' => $workspace->id, 'company' => $company?->id,
            'fingerprint' => $company ? AgentAccess::identity($actor, $company) : null,
        ]);

        Inertia::encryptHistory();
        $response = Inertia::render('Settings/AgentConsent', [
            'challenge' => $nonce,
            'application' => $client->name,
            'destination' => $authorization->getRedirectUri(),
            'recognised' => in_array($client->name, ['Claude', 'ChatGPT'], true),
            'company' => $company ? ['name' => $company->legal_name, 'nif' => $company->tax_identification_number] : null,
            'options' => $company ? array_map(fn (AgentAbility $item): array => $item->option(), AgentAccess::available($company)) : [],
        ])->toResponse($request);

        return $this->protect($response);
    }

    public function decide(ApproveAgentRequest $request, AgentAuthorization $oauth): Response
    {
        $data = $request->validated();
        $pending = $request->session()->get('agent_challenge');
        $workspace = $request->attributes->get('currentWorkspace');
        abort_unless($workspace instanceof Workspace && is_array($pending)
            && hash_equals($pending['nonce'], $data['challenge']) && $pending['until'] > time()
            && $pending['workspace'] === $workspace->id && $pending['actor'] === $request->user()->id, 419);
        try {
            $auth = $oauth->challenge($pending['params']);
        } catch (OAuthServerException) {
            return $this->invalid();
        }
        $client = $auth->getClient();
        abort_unless($client instanceof AgentClient, 400);
        $callback = (string) $auth->getRedirectUri();
        if ($data['decision'] === 'deny') {
            $this->consume($request, $pending['nonce']);
            $destination = $callback.'?'.http_build_query(['error' => 'access_denied', 'state' => $auth->getState()], '', '&', PHP_QUERY_RFC3986);
        } else {
            if (! in_array($client->name, ['ChatGPT', 'Claude'], true) && ! $request->boolean('trust_callback')) {
                throw ValidationException::withMessages(['trust_callback' => 'Confirme o destino da ligação.']);
            }
            $abilities = $data['abilities'];
            if (in_array(AgentAbility::QuoteDraft->value, $abilities, true) && ! $request->boolean('allow_drafts')) {
                throw ValidationException::withMessages(['allow_drafts' => 'Confirme a criação directa de rascunhos.']);
            }
            if (array_intersect(['prepare_quote', 'create_quote_draft'], $abilities)
                && array_diff(['find_customers', 'find_catalogue_items'], $abilities)) {
                throw ValidationException::withMessages(['abilities' => 'Os orçamentos precisam de acesso aos clientes e ao catálogo.']);
            }
            $this->consume($request, $pending['nonce']);
            $destination = DB::transaction(function () use ($request, $auth, $client, $workspace, $data, $abilities, $pending, $oauth): string {
                $actor = IntegrationManagementContext::resolve($request, $workspace->id)->authorize();
                $membership = WorkspaceMembership::query()->where('workspace_id', $workspace->id)->where('user_id', $actor->id)
                    ->where('is_active', true)->lockForUpdate()->firstOrFail();
                $company = LegalEntity::query()->where('workspace_id', $workspace->id)->lockForUpdate()->findOrFail((int) $pending['company']);
                abort_unless($membership->role->canManageWorkspace()
                    && hash_equals($pending['fingerprint'], AgentAccess::identity($actor, $company))
                    && ! array_diff($abilities, array_column(AgentAccess::available($company), 'value')), 403);
                $connection = AgentConnection::query()->create([
                    'agent_client_id' => $client->id, 'user_id' => $actor->id, 'workspace_membership_id' => $membership->id,
                    'workspace_id' => $company->workspace_id, 'legal_entity_id' => $company->id,
                    'identity_hash' => $pending['fingerprint'], 'abilities' => $abilities,
                    'resource' => AgentAuthorization::resource(), 'expires_at' => now()->addDays((int) $data['days']),
                ]);
                $auth->setUser($connection);
                $auth->setAuthorizationApproved(true);
                $redirect = $oauth->server()->completeAuthorizationRequest($auth, new OAuthResponse);
                activity()->performedOn($connection)->causedBy($actor)->event('agent.connected')
                    ->withProperties(['workspace_id' => $workspace->id, 'abilities' => $abilities, 'days' => $data['days']])->log('Ligação autorizada');

                return $redirect->getHeaderLine('Location');
            });
        }
        abort_unless(str_starts_with($destination, $callback.'?'), 400);
        $url = $destination.'&iss='.rawurlencode(AgentAuthorization::issuer());

        return $this->protect($request->header('X-Inertia') ? Inertia::location($url) : redirect()->away($url, 303));
    }

    private function consume(Request $request, string $nonce): void
    {
        abort_unless(Cache::add('agent-consent:'.hash('sha256', $nonce), true, 310), 419);
        $request->session()->forget('agent_challenge');
    }

    private function invalid(): Response
    {
        return $this->protect(response()->json(['error' => 'invalid_request'], 400));
    }

    private function protect(Response $response): Response
    {
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'; base-uri 'none'; object-src 'none'; form-action 'self'");
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}

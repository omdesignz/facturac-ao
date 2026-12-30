<?php

namespace App\Fiscal\Agents;

use App\Actions\ManageAgentTasks;
use App\AgentAbility;
use App\Fiscal\Agt\TaxpayerLookup;
use App\Models\AgentConnection;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use SensitiveParameter;
use Throwable;

final class CompanyTool extends Tool
{
    public function __construct(private readonly AgentAbility $ability, private readonly AgentAccess $access)
    {
        $this->name = $ability->value;
        $this->title = $ability->option()['label'];
        $this->description = $ability->option()['detail'];
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        $tool = parent::toArray();
        $tool['inputSchema']['additionalProperties'] = false;
        $tool['annotations'] = [
            'title' => $this->title, 'readOnlyHint' => $this->ability->mode() === 'read',
            'destructiveHint' => false, 'openWorldHint' => false, 'idempotentHint' => true,
        ];
        $tool['_meta']['securitySchemes'] = [['type' => 'oauth2', 'scopes' => ['mcp:use']]];

        return $tool;
    }

    /** @return array<string,mixed> */
    public function schema(JsonSchema $schema): array
    {
        $page = $schema->integer()->min(1)->max(1000)->description('Página de 20 resultados. Comece em 1.');
        $month = $schema->string()->pattern('^[0-9]{4}-(0[1-9]|1[0-2])$')->description('Mês em Luanda, AAAA-MM. Por omissão, o mês actual.');
        $request = $schema->string()->min(8)->max(80)->description('Identificador único, por exemplo UUID. Reutilize-o apenas para repetir o mesmo pedido.')->required();
        $search = $schema->string()->min(2)->max(80)->description('Parte do nome a procurar.')->required();

        return match ($this->ability) {
            AgentAbility::Company => [],
            AgentAbility::Sales => ['month' => $month],
            AgentAbility::Customers,AgentAbility::Suppliers,AgentAbility::Catalogue,AgentAbility::Prices => ['search' => $search, 'page' => $page],
            AgentAbility::Documents,AgentAbility::Quotes,AgentAbility::Expenses => ['month' => $month, 'page' => $page],
            AgentAbility::Stock,AgentAbility::Receivables => ['page' => $page],
            AgentAbility::CustomerProposal => [
                'request_id' => $request, 'name' => $schema->string()->min(2)->max(180)->required(),
                'nif' => $schema->string()->description('NIF angolano indicado pelo utilizador. Nunca o invente.')->required(),
            ],
            AgentAbility::QuoteDraft,AgentAbility::QuoteProposal => [
                'request_id' => $request, 'customer_id' => $schema->string()->description('Identificador de find_customers.')->required(),
                'days' => $schema->integer()->min(1)->max(90)->description('Dias de validade. Por omissão, 15.'),
                'lines' => $schema->array()->min(1)->max(20)->items($schema->object([
                    'item_id' => $schema->string()->description('Identificador de find_catalogue_items.')->required(),
                    'quantity' => $schema->string()->description('Quantidade decimal, por exemplo 1.25.')->required(),
                ])->withoutAdditionalProperties())->required(),
            ],
        };
    }

    public function handle(#[SensitiveParameter] Request $request, AgentReader $reader, ManageAgentTasks $tasks): Response|ResponseFactory
    {
        $access = $this->access;
        if (! $access->allows($this->ability) || request()->attributes->get(AgentAccess::class) !== $access) {
            return Response::error('Esta ligação não permite a operação.');
        }
        try {
            $input = $this->validated($request->all());
            $result = $this->ability->mode() === 'read'
                ? $reader->read($access, $this->ability, $input)
                : $tasks->submit($access, $this->ability, $input);
            AgentConnection::query()->whereKey($access->connection->id)->update(['last_used_at' => now()]);
            activity('agents')->causedBy($access->actor)->performedOn($access->connection)->event('agent.tool')
                ->withProperties(['workspace_id' => $access->company->workspace_id, 'ability' => $this->name])->log('Operação do agente');

            return Response::structured($result);
        } catch (ValidationException) {
            return Response::error('Reveja os campos, as referências e o identificador do pedido. Use apenas os valores pedidos pela ferramenta.');
        } catch (Throwable $exception) {
            report($exception);

            return Response::error('Não foi possível concluir o pedido. Verifique a ligação, as permissões e os dados na Facturac.');
        }
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    private function validated(#[SensitiveParameter] array $input): array
    {
        $page = ['sometimes', 'integer:strict', 'between:1,1000'];
        $month = ['sometimes', 'string', 'date_format:Y-m', 'regex:/\A20\d{2}-(?:0[1-9]|1[0-2])\z/D'];
        $id = ['required', 'string', 'regex:/\A[A-Za-z0-9._-]{8,80}\z/D'];
        $rules = match ($this->ability) {
            AgentAbility::Company => [],
            AgentAbility::Sales => ['month' => $month],
            AgentAbility::Documents,AgentAbility::Expenses,AgentAbility::Quotes => ['month' => $month, 'page' => $page],
            AgentAbility::Customers,AgentAbility::Catalogue,AgentAbility::Suppliers,AgentAbility::Prices => [
                'search' => ['required', 'string', 'min:2', 'max:80', 'not_regex:/[\p{C}]/u'], 'page' => $page,
            ],
            AgentAbility::Stock,AgentAbility::Receivables => ['page' => $page],
            AgentAbility::CustomerProposal => [
                'request_id' => $id, 'name' => ['required', 'string', 'min:2', 'max:180', 'not_regex:/[\p{C}]/u'],
                'nif' => ['required', 'string', 'regex:'.TaxpayerLookup::FORMAT, 'not_in:0000000000,9999999999'],
            ],
            AgentAbility::QuoteProposal, AgentAbility::QuoteDraft => [
                'request_id' => $id, 'customer_id' => ['required', 'string', 'ulid'], 'days' => ['sometimes', 'integer:strict', 'between:1,90'],
                'lines' => ['required', 'array', 'list', 'min:1', 'max:20'], 'lines.*' => ['required', 'array:item_id,quantity'],
                'lines.*.item_id' => ['required', 'string', 'ulid', 'distinct:ignore_case'],
                'lines.*.quantity' => ['required', 'string', 'regex:/\A(?:[1-9]\d{0,6}(?:\.\d{1,3})?|0\.(?!0{1,3}\z)\d{1,3})\z/D'],
            ],
        };
        $allowed = array_filter(array_keys($rules), fn (string $key): bool => ! str_contains($key, '.'));
        if (array_diff(array_keys($input), $allowed) || (is_array($input['lines'] ?? null) && count($input['lines']) > 20)) {
            throw ValidationException::withMessages(['input' => 'Argumentos inválidos.']);
        }

        return Validator::make($input, $rules)->validate();
    }
}

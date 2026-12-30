<?php

namespace App;

enum AgentAbility: string
{
    case Company = 'company_profile';
    case Sales = 'sales_summary';
    case Documents = 'list_documents';
    case Quotes = 'list_quotes';
    case Customers = 'find_customers';
    case Catalogue = 'find_catalogue_items';
    case Stock = 'low_stock';
    case Suppliers = 'find_suppliers';
    case Expenses = 'list_expenses';
    case Prices = 'compare_purchase_prices';
    case Receivables = 'outstanding_invoices';
    case CustomerProposal = 'prepare_customer';
    case QuoteProposal = 'prepare_quote';
    case QuoteDraft = 'create_quote_draft';

    public function mode(): string
    {
        return match ($this) {
            self::CustomerProposal, self::QuoteProposal => 'review',
            self::QuoteDraft => 'draft',
            default => 'read',
        };
    }

    /** @return list<self> */
    public function dependentAbilities(): array
    {
        return match ($this) {
            self::Customers, self::Catalogue => [self::QuoteProposal, self::QuoteDraft],
            default => [],
        };
    }

    public function feature(): SubscriptionFeature
    {
        return match ($this) {
            self::Stock => SubscriptionFeature::Inventory,
            self::Sales => SubscriptionFeature::Reports,
            default => SubscriptionFeature::Invoicing,
        };
    }

    /** @return array{value:string,label:string,detail:string,mode:string} */
    public function option(): array
    {
        [$label, $detail] = match ($this) {
            self::Company => ['Empresa', 'Nome fiscal, NIF, moeda e estabelecimentos activos.'],
            self::Sales => ['Resumo de vendas', 'Totais mensais de facturação em produção, por tipo e moeda, sem identificar clientes.'],
            self::Documents => ['Documentos emitidos', 'Número, tipo, data, estado e total. Apenas documentos de produção.'],
            self::Quotes => ['Orçamentos', 'Referência, estado, validade e totais.'],
            self::Customers => ['Clientes', 'Pesquisa por nome. Inclui identificador e nome, sem contactos, morada ou NIF.'],
            self::Catalogue => ['Catálogo', 'Artigos activos, códigos, unidades e preços de venda.'],
            self::Stock => ['Stock baixo', 'Artigos abaixo do mínimo, quantidades e estabelecimentos.'],
            self::Suppliers => ['Fornecedores', 'Pesquisa por nome. Sem NIF nem contactos.'],
            self::Expenses => ['Despesas', 'Referências, fornecedores, categorias e valores por pagar. Sem anexos.'],
            self::Prices => ['Preços de compra', 'Histórico de custos por artigo, unidade, moeda e fornecedor.'],
            self::Receivables => ['Por receber', 'Facturas em aberto, prazos, clientes e saldos.'],
            self::CustomerProposal => ['Propor clientes', 'Preparar fichas de clientes para conferir e guardar na Facturac.'],
            self::QuoteProposal => ['Propor orçamentos', 'Só guarda o rascunho depois da sua aprovação na Facturac.'],
            self::QuoteDraft => ['Criar rascunhos de orçamento', 'Permite guardar sem aprovação prévia. Nunca envia, aceita ou converte o orçamento.'],
        };

        return ['value' => $this->value, 'label' => $label, 'detail' => $detail, 'mode' => $this->mode()];
    }
}

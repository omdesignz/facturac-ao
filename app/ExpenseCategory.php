<?php

namespace App;

enum ExpenseCategory: string
{
    case Uncategorised = 'uncategorised';
    case Supplies = 'supplies';
    case Services = 'services';
    case Bank = 'bank';
    case Rent = 'rent';
    case Utilities = 'utilities';
    case Transport = 'transport';
    case Technology = 'technology';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Uncategorised => 'Por classificar',
            self::Supplies => 'Mercadorias e material',
            self::Services => 'Serviços',
            self::Bank => 'Despesas bancárias',
            self::Rent => 'Rendas',
            self::Utilities => 'Água, luz e comunicações',
            self::Transport => 'Transportes',
            self::Technology => 'Tecnologia',
            self::Other => 'Outras despesas',
        };
    }

    /** @return list<array{value:string,label:string}> */
    public static function options(): array
    {
        return array_map(fn (self $category): array => ['value' => $category->value, 'label' => $category->label()], self::cases());
    }
}

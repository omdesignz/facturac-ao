<?php

namespace App\Fiscal\Documents;

/** Stable Portuguese spellings independent of server locale or floating point. */
final class KwanzaInWords
{
    private const array UNITS = [
        'zero', 'um', 'dois', 'três', 'quatro', 'cinco', 'seis', 'sete', 'oito', 'nove',
        'dez', 'onze', 'doze', 'treze', 'catorze', 'quinze', 'dezasseis', 'dezassete', 'dezoito', 'dezanove',
    ];

    private const array TENS = ['', '', 'vinte', 'trinta', 'quarenta', 'cinquenta', 'sessenta', 'setenta', 'oitenta', 'noventa'];

    private const array HUNDREDS = [
        '', 'cento', 'duzentos', 'trezentos', 'quatrocentos', 'quinhentos', 'seiscentos', 'setecentos', 'oitocentos', 'novecentos',
    ];

    public static function format(int $minor): string
    {
        $whole = abs(intdiv($minor, 100));
        $cents = abs($minor % 100);
        $preposition = $whole > 0 && $whole % 1_000_000 === 0 ? ' de ' : ' ';
        $value = self::number($whole).$preposition.($whole === 1 ? 'kwanza' : 'kwanzas');

        if ($cents > 0) {
            $value .= ' e '.self::number($cents).($cents === 1 ? ' cêntimo' : ' cêntimos');
        }

        return ($minor < 0 ? 'menos ' : '').$value;
    }

    private static function number(int $value): string
    {
        if ($value < 20) {
            return self::UNITS[$value];
        }
        if ($value === 100) {
            return 'cem';
        }
        if ($value < 1000) {
            $scale = $value < 100 ? 10 : 100;
            $names = $value < 100 ? self::TENS : self::HUNDREDS;
            $suffix = $value % $scale;

            return $names[intdiv($value, $scale)].($suffix ? ' e '.self::number($suffix) : '');
        }

        [$scale, $one, $many] = match (true) {
            $value >= 1_000_000_000_000 => [1_000_000_000_000, 'um bilião', ' biliões'],
            $value >= 1_000_000 => [1_000_000, 'um milhão', ' milhões'],
            default => [1000, 'mil', ' mil'],
        };
        $group = intdiv($value, $scale);
        $prefix = $group === 1 ? $one : self::number($group).$many;
        $rest = $value % $scale;
        if ($rest === 0) {
            return $prefix;
        }

        $join = $rest < 100 || ($rest < 1000 && $rest % 100 === 0) ? ' e ' : ' ';

        return $prefix.$join.self::number($rest);
    }
}

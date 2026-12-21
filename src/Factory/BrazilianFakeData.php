<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Factory;

use GouveaTech\BrazilianData\Cep;
use GouveaTech\BrazilianData\Cnpj;
use GouveaTech\BrazilianData\Cpf;
use GouveaTech\BrazilianData\Phone;
use GouveaTech\Persistence\Exception\FactoryException;

/**
 * PT-BR synthetic documents and contacts, checked with gouveatech/brazilian-data (an optional dependency:
 * `composer require --dev gouveatech/brazilian-data`).
 *
 * The CPF and CNPJ numbers have valid check digits, so they are structurally indistinguishable from real ones and
 * a generated number may coincide with a real person's or company's. Use them only in test databases; never send
 * them to government, payment or credit services, and never present them as real.
 */
final class BrazilianFakeData
{
    private const MAX_TRIES = 100;

    private const CITIES = [
        ['São Paulo', 'SP'], ['Campinas', 'SP'], ['Rio de Janeiro', 'RJ'], ['Belo Horizonte', 'MG'],
        ['Curitiba', 'PR'], ['Porto Alegre', 'RS'], ['Florianópolis', 'SC'], ['Salvador', 'BA'],
        ['Recife', 'PE'], ['Fortaleza', 'CE'], ['Belém', 'PA'], ['Manaus', 'AM'], ['Goiânia', 'GO'],
        ['Brasília', 'DF'], ['Vitória', 'ES'], ['Natal', 'RN'], ['João Pessoa', 'PB'], ['Maceió', 'AL'],
        ['Aracaju', 'SE'], ['Teresina', 'PI'], ['São Luís', 'MA'], ['Cuiabá', 'MT'], ['Campo Grande', 'MS'],
        ['Porto Velho', 'RO'], ['Rio Branco', 'AC'], ['Boa Vista', 'RR'], ['Macapá', 'AP'], ['Palmas', 'TO'],
    ];

    public function __construct(private readonly FakeData $fake = new FakeData())
    {
        if (!class_exists(Cpf::class)) {
            throw new FactoryException('BrazilianFakeData requires gouveatech/brazilian-data ^0.2.');
        }
    }

    public static function isAvailable(): bool
    {
        return class_exists(Cpf::class);
    }

    /** "123.456.789-09", or 11 digits when `$formatted` is false. */
    public function cpf(bool $formatted = true): string
    {
        return $this->checked(function (): string {
            $digits = $this->fake->digits(9);
            if (count_chars($digits, 3) === $digits[0]) {
                return '';
            }

            return self::withCheckDigits($digits, [10, 9, 8, 7, 6, 5, 4, 3, 2], [11, 10, 9, 8, 7, 6, 5, 4, 3, 2]);
        }, static fn (string $cpf): bool => Cpf::isValid($cpf), $formatted ? Cpf::format(...) : null);
    }

    /** "12.345.678/0001-95" (numeric CNPJ, branch 0001), or 14 digits when `$formatted` is false. */
    public function cnpj(bool $formatted = true): string
    {
        return $this->checked(function (): string {
            $base = $this->fake->digits(8) . '0001';
            if (count_chars(substr($base, 0, 8), 3) === $base[0]) {
                return '';
            }

            return self::withCheckDigits($base, [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2], [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]);
        }, static fn (string $cnpj): bool => Cnpj::isValid($cnpj), $formatted ? Cnpj::format(...) : null);
    }

    /** "01310-100", or 8 digits. Structurally valid; not guaranteed to be an assigned postal code. */
    public function cep(bool $formatted = true): string
    {
        return $this->checked(
            fn (): string => (string) $this->fake->int(1, 9) . $this->fake->digits(7),
            static fn (string $cep): bool => Cep::isValid($cep),
            $formatted ? Cep::format(...) : null,
        );
    }

    /** "(11) 98765-4321", with an area code in use. */
    public function mobilePhone(bool $formatted = true): string
    {
        return $this->checked(
            fn (): string => $this->fake->pick(Phone::areaCodes()) . '9' . $this->fake->int(6, 9) . $this->fake->digits(7),
            static fn (string $phone): bool => Phone::isValid($phone),
            $formatted ? Phone::format(...) : null,
        );
    }

    /** "(11) 3456-7890", with an area code in use. */
    public function landline(bool $formatted = true): string
    {
        return $this->checked(
            fn (): string => $this->fake->pick(Phone::areaCodes()) . $this->fake->int(2, 5) . $this->fake->digits(7),
            static fn (string $phone): bool => Phone::isValid($phone),
            $formatted ? Phone::format(...) : null,
        );
    }

    /** @return array{city: string, state: string} */
    public function city(): array
    {
        [$city, $state] = $this->fake->pick(self::CITIES);

        return ['city' => $city, 'state' => $state];
    }

    public function state(): string
    {
        return $this->city()['state'];
    }

    /**
     * @param callable(): string $generate returns '' to ask for another candidate
     * @param callable(string): bool $valid
     * @param (callable(string): string)|null $format
     */
    private function checked(callable $generate, callable $valid, ?callable $format): string
    {
        for ($try = 0; $try < self::MAX_TRIES; $try++) {
            $candidate = $generate();
            if ($candidate !== '' && $valid($candidate)) {
                return $format === null ? $candidate : $format($candidate);
            }
        }

        throw new FactoryException('Could not generate a valid value; check the gouveatech/brazilian-data version.');
    }

    /**
     * Mod-11 check digits shared by CPF and CNPJ.
     *
     * @param list<int> $firstWeights
     * @param list<int> $secondWeights
     */
    private static function withCheckDigits(string $digits, array $firstWeights, array $secondWeights): string
    {
        foreach ([$firstWeights, $secondWeights] as $weights) {
            $sum = 0;
            foreach ($weights as $i => $weight) {
                $sum += (int) $digits[$i] * $weight;
            }
            $rest = $sum % 11;
            $digits .= (string) ($rest < 2 ? 0 : 11 - $rest);
        }

        return $digits;
    }
}

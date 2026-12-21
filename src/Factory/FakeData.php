<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Factory;

use DateTimeImmutable;
use DateTimeZone;
use GouveaTech\Persistence\Exception\FactoryException;

/**
 * Deterministic synthetic data for tests and seeders: the same seed always yields the same sequence, on every
 * PHP version and platform (SHA-256 counter stream with rejection sampling; no mt_rand state).
 *
 * Not cryptographically secure and not meant to be: never use it for tokens, passwords or identifiers that must
 * be unpredictable. E-mail addresses use the reserved `example.test` domain, so they can never reach a mailbox.
 */
final class FakeData
{
    private const MAX_RANGE = 0xFFFFFFFFFFFF; // 48 bits

    private const FIRST_NAMES = [
        'Ana', 'Beatriz', 'Bruno', 'Camila', 'Carlos', 'Daniel', 'Eduarda', 'Felipe', 'Fernanda', 'Gabriel',
        'Helena', 'Igor', 'Isabela', 'João', 'Juliana', 'Larissa', 'Lucas', 'Luíza', 'Marcos', 'Mariana',
        'Mateus', 'Natália', 'Otávio', 'Paula', 'Pedro', 'Rafaela', 'Rodrigo', 'Sofia', 'Thiago', 'Vitória',
    ];

    private const LAST_NAMES = [
        'Almeida', 'Araújo', 'Barbosa', 'Cardoso', 'Carvalho', 'Castro', 'Costa', 'Dias', 'Fernandes', 'Ferreira',
        'Gomes', 'Lima', 'Martins', 'Melo', 'Moreira', 'Nascimento', 'Oliveira', 'Pereira', 'Ribeiro', 'Rocha',
        'Rodrigues', 'Santos', 'Silva', 'Souza', 'Teixeira',
    ];

    private const WORDS = [
        'agenda', 'arquivo', 'bloco', 'caderno', 'campo', 'cliente', 'conta', 'contrato', 'dado', 'entrega',
        'equipe', 'etapa', 'fluxo', 'grupo', 'item', 'lista', 'meta', 'nota', 'ordem', 'painel',
        'pedido', 'plano', 'projeto', 'registro', 'relatório', 'serviço', 'tarefa', 'tema', 'valor', 'versão',
    ];

    private int $counter = 0;

    private string $buffer = '';

    /** @var array<string, int> */
    private array $sequences = [];

    public function __construct(private readonly string|int $seed = 'gouveatech')
    {
    }

    public function seed(): string|int
    {
        return $this->seed;
    }

    /** 1, 2, 3... per name; factories use it so their rows stay unique across clones and states. */
    public function sequence(string $name = 'default'): int
    {
        return $this->sequences[$name] = ($this->sequences[$name] ?? 0) + 1;
    }

    /** Uniform integer in [min, max]; the range may span at most 2^48 values. */
    public function int(int $min, int $max): int
    {
        if ($min > $max) {
            throw new FactoryException('The minimum cannot exceed the maximum.');
        }
        // Compare before subtracting: $max - $min overflows to float for very wide ranges.
        if ($min < 0 && $max > PHP_INT_MAX + $min) {
            throw new FactoryException('The range may span at most 2^48 values.');
        }
        $span = $max - $min;
        if ($span > self::MAX_RANGE) {
            throw new FactoryException('The range may span at most 2^48 values.');
        }
        if ($span === 0) {
            return $min;
        }

        $range = $span + 1;
        $limit = intdiv(self::MAX_RANGE + 1, $range) * $range;
        do {
            $value = $this->next48();
        } while ($value >= $limit);

        return $min + $value % $range;
    }

    public function float(float $min, float $max, int $decimals = 2): float
    {
        if ($decimals < 0 || $decimals > 6 || !is_finite($min) || !is_finite($max) || $min > $max) {
            throw new FactoryException('Floats need finite bounds in order and 0-6 decimals.');
        }
        $scale = 10 ** $decimals;
        $scaledMin = $min * $scale;
        $scaledMax = $max * $scale;
        if (!is_finite($scaledMin) || !is_finite($scaledMax)
            || $scaledMin < (float) PHP_INT_MIN || $scaledMax >= (float) PHP_INT_MAX) {
            throw new FactoryException('Float bounds exceed the supported numeric range.');
        }
        $low = (int) ceil($scaledMin);
        $high = (int) floor($scaledMax);
        if ($low > $high) {
            throw new FactoryException('No value with that many decimals lies in the range.');
        }

        return round($this->int($low, $high) / $scale, $decimals);
    }

    public function bool(float $probability = 0.5): bool
    {
        if ($probability < 0.0 || $probability > 1.0) {
            throw new FactoryException('The probability must be between 0 and 1.');
        }

        return $this->int(0, 999_999) < (int) round($probability * 1_000_000);
    }

    /**
     * @template T
     * @param array<array-key, T> $items
     * @return T
     */
    public function pick(array $items): mixed
    {
        if ($items === []) {
            throw new FactoryException('Cannot pick from an empty list.');
        }
        $values = array_values($items);

        return $values[$this->int(0, count($values) - 1)];
    }

    /** @return non-empty-string */
    public function digits(int $length): string
    {
        return $this->characters($length, '0123456789');
    }

    /** @return non-empty-string */
    public function letters(int $length): string
    {
        return $this->characters($length, 'abcdefghijklmnopqrstuvwxyz');
    }

    /** @return list<string> */
    public function words(int $count): array
    {
        if ($count < 1 || $count > 100) {
            throw new FactoryException('Ask for 1 to 100 words.');
        }
        $words = [];
        for ($i = 0; $i < $count; $i++) {
            $words[] = $this->pick(self::WORDS);
        }

        return $words;
    }

    public function sentence(int $words = 6): string
    {
        $text = implode(' ', $this->words($words));

        return ucfirst($text) . '.';
    }

    public function firstName(): string
    {
        return $this->pick(self::FIRST_NAMES);
    }

    public function lastName(): string
    {
        return $this->pick(self::LAST_NAMES);
    }

    public function name(): string
    {
        return $this->firstName() . ' ' . $this->lastName() . ' ' . $this->lastName();
    }

    /** A unique address at the reserved `example.test` domain (RFC 2606), e.g. `ana.silva.3@example.test`. */
    public function email(?string $name = null): string
    {
        $name ??= $this->firstName() . ' ' . $this->lastName();
        $ascii = strtolower(strtr($name, [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o',
            'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ü' => 'u', 'ç' => 'c', 'Á' => 'a', 'Â' => 'a', 'É' => 'e',
            'Í' => 'i', 'Ó' => 'o', 'Ô' => 'o', 'Ú' => 'u', 'Ç' => 'c',
        ]));
        $local = trim(preg_replace('/[^a-z0-9]+/', '.', $ascii) ?? '', '.');
        if ($local === '') {
            $local = 'user';
        }

        return substr($local, 0, 48) . '.' . $this->sequence('email') . '@example.test';
    }

    /** RFC 4122 version 4 layout, from the deterministic stream (not random in the security sense). */
    public function uuid(): string
    {
        $bytes = $this->bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
        $hex = bin2hex($bytes);

        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20));
    }

    /** `Y-m-d` between two dates (inclusive), interpreted in UTC. */
    public function date(string $from = '2000-01-01', string $to = '2030-12-31'): string
    {
        return $this->instant($from, $to)->format('Y-m-d');
    }

    /** `Y-m-d H:i:s` UTC between two instants (inclusive). */
    public function dateTime(string $from = '2000-01-01 00:00:00', string $to = '2030-12-31 23:59:59'): string
    {
        return $this->instant($from, $to)->format('Y-m-d H:i:s');
    }

    /** @internal Raw stream bytes, for generators built on top (BrazilianFakeData). */
    public function bytes(int $length): string
    {
        if ($length < 1 || $length > 4096) {
            throw new FactoryException('Ask for 1 to 4096 bytes.');
        }
        while (strlen($this->buffer) < $length) {
            $this->buffer .= hash('sha256', $this->seed . ':' . $this->counter, true);
            $this->counter++;
        }
        $bytes = substr($this->buffer, 0, $length);
        $this->buffer = substr($this->buffer, $length);

        return $bytes;
    }

    /** @return non-empty-string */
    private function characters(int $length, string $alphabet): string
    {
        if ($length < 1 || $length > 1024) {
            throw new FactoryException('Ask for 1 to 1024 characters.');
        }
        $last = strlen($alphabet) - 1;
        $text = '';
        for ($i = 0; $i < $length; $i++) {
            $text .= $alphabet[$this->int(0, $last)];
        }

        return $text;
    }

    private function instant(string $from, string $to): DateTimeImmutable
    {
        $utc = new DateTimeZone('UTC');
        $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', strlen($from) === 10 ? $from . ' 00:00:00' : $from, $utc);
        $end = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', strlen($to) === 10 ? $to . ' 23:59:59' : $to, $utc);
        if ($start === false || $end === false || $start > $end) {
            throw new FactoryException('Dates must be Y-m-d or Y-m-d H:i:s, with the start not after the end.');
        }

        return $start->setTimestamp($this->int($start->getTimestamp(), $end->getTimestamp()));
    }

    private function next48(): int
    {
        $bytes = $this->bytes(6);
        $value = 0;
        for ($i = 0; $i < 6; $i++) {
            $value = ($value << 8) | ord($bytes[$i]);
        }

        return $value;
    }
}

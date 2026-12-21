<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Schema;

/** Portable column types and the defaults each one accepts. The SQL type per database is chosen by Grammar. */
enum ColumnType
{
    case Id;
    case ForeignId;
    case SmallInteger;
    case Integer;
    case BigInteger;
    case Decimal;
    case Double;
    case Boolean;
    case String;
    case Text;
    case Date;
    case DateTime;
    case Json;
    case Uuid;
    case Binary;

    public function isNumeric(): bool
    {
        return in_array($this, [self::ForeignId, self::SmallInteger, self::Integer, self::BigInteger, self::Decimal, self::Double], true);
    }

    public function acceptsDefault(): bool
    {
        return !in_array($this, [self::Id, self::Text, self::Json, self::Binary], true);
    }

    public function acceptsValue(string|int|float|bool|null $value): bool
    {
        if ($value === null) {
            return true;
        }

        return match ($this) {
            self::ForeignId, self::SmallInteger, self::Integer, self::BigInteger => is_int($value),
            self::Decimal => is_int($value) || (is_float($value) && is_finite($value))
                || (is_string($value) && preg_match('/\A-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?\z/D', $value) === 1),
            self::Double => is_int($value) || (is_float($value) && is_finite($value)),
            self::Boolean => is_bool($value),
            self::String, self::Date, self::DateTime, self::Uuid => is_string($value),
            self::Id, self::Text, self::Json, self::Binary => false,
        };
    }
}

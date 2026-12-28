<?php

declare(strict_types=1);

namespace Ladybug\Bulk;

use Ladybug\Exception\InvalidArgumentException;
use Ladybug\Exception\TypeException;
use Ladybug\Silence;
use Ladybug\Utc;

/**
 * Writes rows to a temporary CSV file for `COPY FROM`, in the dialect liblbug reads.
 *
 * `COPY FROM` is the only bulk path liblbug offers, and it takes a file — so the fast route
 * from PHP is to spool one. What matters is that the dialect matches exactly, because a
 * mismatch here does not fail: it stores the wrong value.
 *
 * Verified against liblbug 0.24.1:
 * - an empty unquoted field is NULL, so `null` writes as nothing at all
 * - quotes are doubled, RFC 4180 style, and text is always quoted, so no value can be taken for
 *   NULL or lose characters
 * - without a pinned dialect the reader guesses one from the file, see {@see DIALECT}
 * - a NUL byte cannot be carried: liblbug's C API cuts a string at the first NUL on the way back
 * - a newline inside a quoted field needs `PARALLEL=FALSE` on the copy, which is why
 *   {@see needsSerialRead()} exists — paying for it unconditionally would halve throughput
 *
 * @internal
 */
final class CsvSpool
{
    /**
     * The `COPY FROM` options that match what this class writes. Left to itself, liblbug
     * sniffs them from the content: a `|`, `;` or tab in a value can become the delimiter and
     * `'` the quote, and rows then change or vanish without an error.
     */
    public const DIALECT = "auto_detect=false, delim=',', quote='\"', escape='\"', header=false";

    private const DELIMITER = ',';

    private const QUOTE = '"';

    /** A block of this size is written at once: a warning handler for each row costs time. */
    private const BLOCK = 65536;

    /** @var resource */
    private $handle;

    private string $buffer = '';

    private int $rows = 0;

    private bool $sawNewline = false;

    /** @var array<int, int> field position => number of the first row with an empty string there */
    private array $emptyStrings = [];

    private function __construct(public readonly string $path)
    {
        $handle = Silence::call(fn() => fopen($this->path, 'wb'));
        if ($handle === false) {
            throw new InvalidArgumentException("Could not open the temporary copy file {$this->path} for writing.");
        }

        $this->handle = $handle;
    }

    public static function create(): self
    {
        $path = Silence::call(static fn(): string|false => tempnam(sys_get_temp_dir(), 'ladybug-copy-'));
        if ($path === false) {
            throw new InvalidArgumentException('Could not create a temporary file for COPY FROM.');
        }

        // The database reads this file back; nothing else has any business in it.
        Silence::call(static fn(): bool => chmod($path, 0o600));

        return new self($path);
    }

    /**
     * @param list<mixed>      $values     already ordered to match the copy's column list
     * @param array<int, true> $dateFields field positions that go into a DATE column
     */
    public function writeRow(array $values, array $dateFields = []): void
    {
        $fields = [];
        foreach ($values as $position => $value) {
            $field = $this->encode($value, isset($dateFields[$position]));
            // Only an empty string is written as just two quotes.
            if ($field === self::QUOTE . self::QUOTE) {
                $this->emptyStrings[$position] ??= $this->rows + 1;
            }

            $fields[] = $field;
        }

        $line = implode(self::DELIMITER, $fields);
        if ($line === '') {
            throw new TypeException(\sprintf(
                'Row %d is an empty line in CSV, which liblbug skips without an error. A row with no '
                . 'value, or with a single null, needs CREATE.',
                $this->rows + 1,
            ));
        }

        // A large line is written as it is: a copy in the buffer costs its size in memory once more.
        if (\strlen($line) >= self::BLOCK) {
            $this->flush();
            $this->write($line);
            $this->write("\n");
        } else {
            $this->buffer .= $line . "\n";
            if (\strlen($this->buffer) >= self::BLOCK) {
                $this->flush();
            }
        }

        ++$this->rows;
    }

    public function rows(): int
    {
        return $this->rows;
    }

    /**
     * Where empty strings went. COPY stores one only in a STRING column and silently turns it
     * into NULL in every other type, so whoever runs the copy has to check the target.
     *
     * @return array<int, int> field position => number of the first row with an empty string there
     */
    public function emptyStrings(): array
    {
        return $this->emptyStrings;
    }

    /**
     * True when a value contained a line break. liblbug's parallel CSV reader rejects those
     * outright ("Quoted newlines are not supported in parallel CSV reader"), so the copy has
     * to ask for a serial read — but only then.
     */
    public function needsSerialRead(): bool
    {
        return $this->sawNewline;
    }

    /** Writes the rest of the rows. The file is complete only after this call. */
    public function close(): void
    {
        $this->flush();

        if (\is_resource($this->handle)) {
            fclose($this->handle);
        }
    }

    public function discard(): void
    {
        $this->buffer = '';
        $this->close();
        Silence::call(fn(): bool => unlink($this->path));
    }

    private function flush(): void
    {
        $data = $this->buffer;
        if ($data === '') {
            return;
        }

        $this->buffer = '';
        $this->write($data);
    }

    private function write(string $data): void
    {
        // A short write is not false, and liblbug can load a cut last line as a smaller number.
        if (Silence::call(fn(): int|false => fwrite($this->handle, $data)) !== \strlen($data)) {
            throw new InvalidArgumentException(
                "Could not write to the temporary copy file {$this->path}. The disk can be full.",
            );
        }
    }

    private function encode(mixed $value, bool $isDate): string
    {
        return match (true) {
            // An empty unquoted field is how liblbug spells NULL. A quoted empty string is
            // an empty string, so the two stay distinguishable.
            $value === null => '',
            \is_bool($value) => $value ? 'true' : 'false',
            \is_int($value) => (string) $value,
            \is_float($value) => $this->float($value),
            // A date is checked first: it has a dialect of its own and must never be
            // flattened into text, however it would stringify.
            $value instanceof \DateTimeInterface => $this->temporal($value, $isDate),
            // Before the text arm: a Stringable subclass, such as CarbonInterval, has a string
            // for a person, which is not the value of the interval.
            $value instanceof \DateInterval => throw new TypeException(\sprintf(
                'Cannot copy a value of type %s. copyInto() does not write an interval; '
                . 'use CREATE with a parameter instead.',
                get_debug_type($value),
            )),
            // Text has exactly one way into the file, whether the caller passed a string or
            // an object that returns one — so whatever string() refuses, an object cannot get
            // past. As two arms these had two sets of rules, and the second one skipped the
            // empty-string guard: an empty Stringable was stored as NULL.
            \is_string($value) || $value instanceof \Stringable => $this->string((string) $value),
            default => throw new TypeException(\sprintf(
                'Cannot copy a value of type %s. copyInto() takes scalars, null, DateTimeInterface and Stringable; '
                . 'for lists, structs or maps use CREATE with parameters instead.',
                get_debug_type($value),
            )),
        };
    }

    /**
     * The only route from a PHP string to a field in the file, which is why it does the
     * escaping too: nothing else here writes text, so there is nothing that can forget the
     * guard below.
     */
    private function string(string $value): string
    {
        // liblbug's C API returns strings NUL-terminated, so the value would come back cut.
        if (str_contains($value, "\0")) {
            throw new TypeException(
                'Cannot copy a string with a NUL byte: liblbug cannot read it back unchanged.',
            );
        }

        if (str_contains($value, "\n") || str_contains($value, "\r")) {
            $this->sawNewline = true;
        }

        return self::QUOTE . str_replace(self::QUOTE, self::QUOTE . self::QUOTE, $value) . self::QUOTE;
    }

    /**
     * CSV carries no type, so the same text has to satisfy whichever column it lands in. A
     * DATE column rejects "1815-12-10 00:00:00.000000" outright, while both DATE and TIMESTAMP
     * accept "1815-12-10" — so a value with no time component is written date-only. That
     * loses nothing: a TIMESTAMP at midnight parses back to the same instant.
     *
     * The text has the wall time in UTC, except for a DATE column: a date is a calendar day, so
     * it keeps the day of its own zone. A time other than midnight stays in the text there, and
     * liblbug refuses it.
     */
    private function temporal(\DateTimeInterface $value, bool $isDate): string
    {
        // A plain copy of a subclass, so that none of its methods is called.
        if ($value::class !== \DateTimeImmutable::class && $value::class !== \DateTime::class) {
            $value = \DateTimeImmutable::createFromInterface($value);
        }

        // Z is the offset in seconds. One format() tells it and writes the text of a UTC value.
        [$text, $offset] = explode('|', $value->format('Y-m-d H:i:s.u|Z'));
        if (!$isDate && $offset !== '0') {
            $text = Utc::of($value)->format('Y-m-d H:i:s.u');
        }

        return str_ends_with($text, ' 00:00:00.000000') ? substr($text, 0, -16) : $text;
    }

    /**
     * Shortest representation that reads back as the same double, with a decimal point
     * regardless of locale — (string) honours precision, which can silently round.
     */
    private function float(float $value): string
    {
        if (is_nan($value) || is_infinite($value)) {
            throw new TypeException(\sprintf(
                'Cannot copy the float value %s: CSV has no representation liblbug reads back as this number.',
                var_export($value, true),
            ));
        }

        $shortest = var_export($value, true);

        return str_contains($shortest, 'E') || str_contains($shortest, '.')
            ? $shortest
            : $shortest . '.0';
    }
}

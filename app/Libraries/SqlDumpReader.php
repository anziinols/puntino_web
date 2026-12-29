<?php

namespace App\Libraries;

use Generator;
use RuntimeException;

/**
 * Reads the rows out of an SQL dump (mysqldump, phpMyAdmin or DbBackupService) without running any of it: only its
 * INSERT statements are looked at, so a DROP or DELETE in the file does nothing. Reads the file piece by piece; at most
 * one statement is in memory at a time.
 */
class SqlDumpReader
{
    private const SPACE = " \t\r\n";
    private const NAME  = '(?:`(?:[^`]|``)+`|[\w$]+)';

    /** One value: a text, NULL, a number, or hexadecimal or binary digits. */
    private const VALUE = '~(?:_[a-z0-9]+\s*)?(?:'
        . '(?<text>\'[^\'\\\\]*+(?:(?:\\\\.|\'\')[^\'\\\\]*+)*+\'|"[^"\\\\]*+(?:(?:\\\\.|"")[^"\\\\]*+)*+")'
        . '|(?<null>NULL\b)|0x(?<hex>[0-9a-f]+)\b|x\'(?<hex2>[0-9a-f]*)\'|b\'(?<bits>[01]+)\''
        . '|(?<number>[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?)(?![\w.]))~Ais';

    /** @var resource */
    private $file;
    private string $buffer    = '';
    private int $pos          = 0;
    private string $delimiter = ';';

    public function __construct(private string $path)
    {
    }

    /**
     * Every row of the tables wanted, as they come in the file.
     *
     * @param callable(string): bool $wanted asked once per INSERT statement, with the name of its table
     *
     * @return Generator<int, array{0: string, 1: array<string, string|null>}> table, and its row by column name
     */
    public function rows(callable $wanted): Generator
    {
        $this->file = fopen($this->path, 'rb') ?: throw new RuntimeException('The file could not be opened.');

        [$this->buffer, $this->pos, $this->delimiter] = ['', 0, ';'];
        [$columns, $databases]                        = [[], []];

        if ($this->peek(3) === "\xEF\xBB\xBF") { // the mark some editors put at the start of a text file
            $this->take(3);
        }

        try {
            while (($sql = $this->statement()) !== null) {
                if (preg_match('~^USE\s+(' . self::NAME . ')~i', $sql, $m)) {
                    $databases[self::name($m[1])] = true;
                    if (count($databases) > 1) {
                        throw new RuntimeException('The file holds more than one database. Export only the Puntino database.');
                    }
                } elseif (preg_match('~^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?((?:' . self::NAME . '\s*\.\s*)?' . self::NAME . ')\s*\(~i', $sql, $m)) {
                    preg_match_all('~^\s*(`(?:[^`]|``)+`)\s+\w~m', $sql, $names);
                    $columns[self::name($m[1])] = array_map(self::name(...), $names[1]);
                } elseif (preg_match('~^(?:INSERT|REPLACE)\b~i', $sql)) {
                    if (! preg_match('~^\w+\s+(?:(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE)\s+)*(?:INTO\s+)?((?:' . self::NAME . '\s*\.\s*)?' . self::NAME . ')\s*(?:\(([^()]*)\)\s*)?VALUES?\s*(?=\()~i', $sql, $m)) {
                        throw new RuntimeException('The file has an INSERT of a kind that cannot be read: ' . mb_strimwidth($sql, 0, 60, '…'));
                    }
                    $table = self::name($m[1]);

                    if (! $wanted($table)) {
                        continue;
                    }
                    $names = $columns[$table] ?? [];
                    if (($m[2] ?? '') !== '') {
                        preg_match_all('~' . self::NAME . '~', $m[2], $list);
                        $names = array_map(self::name(...), $list[0]);
                    }
                    if ($names === []) {
                        throw new RuntimeException("The file does not say which columns the rows of {$table} have. Export it with the table structure.");
                    }

                    foreach ($this->tuples($sql, strlen($m[0]), $table) as $values) {
                        if (count($values) !== count($names)) {
                            throw new RuntimeException("A row of {$table} has " . count($values) . ' values for ' . count($names) . ' columns.');
                        }

                        yield [$table, array_combine($names, $values)];
                    }
                }
            }
        } finally {
            fclose($this->file);
        }
    }

    /** The rows of one INSERT statement, from its first bracket on. */
    private function tuples(string $sql, int $at, string $table): Generator
    {
        do {
            $at += strspn($sql, self::SPACE, $at);
            if (($sql[$at] ?? '') !== '(') {
                throw self::unreadable($table);
            }
            $row = [];

            do {
                $at++; // the bracket or the comma
                $at += strspn($sql, self::SPACE, $at);
                if (! preg_match(self::VALUE, $sql, $m, PREG_UNMATCHED_AS_NULL, $at)) {
                    throw self::unreadable($table);
                }
                $row[] = match (true) {
                    $m['text'] !== null   => self::unescape($m['text']),
                    $m['number'] !== null => $m['number'],
                    $m['null'] !== null   => null,
                    $m['bits'] !== null   => (string) bindec($m['bits']),
                    default               => (string) hex2bin($m['hex'] ?? $m['hex2']),
                };
                $at += strlen($m[0]);
                $at += strspn($sql, self::SPACE, $at);
            } while (($sql[$at] ?? '') === ',');

            if (($sql[$at] ?? '') !== ')') {
                throw self::unreadable($table);
            }

            yield $row;

            $at++;
            $at += strspn($sql, self::SPACE, $at);
            $more = ($sql[$at] ?? '') === ',';
            $at++;
        } while ($more);

        if ($at <= strlen($sql) && ! preg_match('~\G(?:ON\s+DUPLICATE|AS)\s~i', $sql, $m, 0, $at - 1)) {
            throw self::unreadable($table);
        }
    }

    private static function unreadable(string $table): RuntimeException
    {
        return new RuntimeException("A row of {$table} cannot be read. The file may be damaged or not complete.");
    }

    /** The text between the quotes, as MySQL reads it. */
    private static function unescape(string $quoted): string
    {
        static $escapes = null;

        [$quote, $text] = [$quoted[0], substr($quoted, 1, -1)];

        if (strpbrk($text, '\\' . $quote) === false) {
            return $text;
        }
        if ($escapes === null) {
            foreach (range(0, 255) as $code) {
                $escapes['\\' . chr($code)] = chr($code); // a backslash before any other character counts for nothing
            }
            $escapes = ['\\0' => "\0", '\\b' => "\x08", '\\n' => "\n", '\\r' => "\r", '\\t' => "\t", '\\Z' => "\x1A", '\\%' => '\\%', '\\_' => '\\_'] + $escapes;
        }

        return strtr($text, $escapes + [$quote . $quote => $quote]);
    }

    /** A name without its quotes, and without the database before it. */
    private static function name(string $name): string
    {
        preg_match('~' . self::NAME . '$~', trim($name), $m);

        return str_starts_with($m[0], '`') ? str_replace('``', '`', substr($m[0], 1, -1)) : $m[0];
    }

    /** The next statement without its comments, or null at the end of the file. */
    private function statement(): ?string
    {
        $sql = '';

        while (true) {
            if ($sql === '') {
                $this->skipSpace();
                if (preg_match('~^DELIMITER\s~i', $this->peek(10))) { // around stored routines, whose text has ; in it
                    $this->take(10);
                    $this->delimiter = trim($this->until("\n")) ?: ';';

                    continue;
                }
            }

            $sql .= $this->until('\'"`#-/' . $this->delimiter[0]);
            $char = $this->peek(1);

            if ($char === '') {
                return $sql === '' ? null : rtrim($sql);
            }
            if ($this->peek(strlen($this->delimiter)) === $this->delimiter) {
                $this->take(strlen($this->delimiter));
                if ($sql !== '') {
                    return rtrim($sql);
                }
            } elseif ($char === '#' || preg_match('~^--(?:\s|$)~', $this->peek(3))) {
                $this->until("\n");
            } elseif ($this->peek(2) === '/*') {
                $this->comment();
                $sql .= $sql === '' ? '' : ' ';
            } elseif (in_array($char, ["'", '"', '`'], true)) {
                $sql .= $this->quoted($char);
            } else {
                $sql .= $this->take(1);
            }
        }
    }

    private function quoted(string $quote): string
    {
        $text = $this->take(1);

        while (true) {
            $text .= $this->until($quote === '`' ? '`' : '\\' . $quote);

            switch ($this->peek(1)) {
                case '':
                    throw new RuntimeException('The file ends in the middle of a value: it is not complete.');

                case '\\':
                    $text .= $this->take(2);
                    break;

                default:
                    return $text . $this->take(1); // a doubled quote goes on as the next quoted piece
            }
        }
    }

    private function comment(): void
    {
        $this->take(2);

        do {
            $this->until('*');
            $end = $this->peek(2);
            $this->take($end === '*/' ? 2 : 1);
        } while ($end !== '*/' && $end !== '');
    }

    private function skipSpace(): void
    {
        do {
            $this->pos += strspn($this->buffer, self::SPACE, $this->pos);
        } while ($this->pos >= strlen($this->buffer) && $this->fill());
    }

    /** Everything up to the first of these characters, or up to the end of the file. */
    private function until(string $stops): string
    {
        $text = '';

        do {
            $length     = strcspn($this->buffer, $stops, $this->pos);
            $text      .= substr($this->buffer, $this->pos, $length);
            $this->pos += $length;
        } while ($this->pos >= strlen($this->buffer) && $this->fill());

        return $text;
    }

    private function peek(int $length): string
    {
        while (strlen($this->buffer) - $this->pos < $length && $this->fill());

        return substr($this->buffer, $this->pos, $length);
    }

    private function take(int $length): string
    {
        $text       = $this->peek($length);
        $this->pos += strlen($text);

        return $text;
    }

    /** Reads on. False at the end of the file. */
    private function fill(): bool
    {
        $more = (string) fread($this->file, 262144);

        if ($more === '') {
            return false;
        }
        $this->buffer = substr($this->buffer, $this->pos) . $more;
        $this->pos    = 0;

        return true;
    }
}

<?php

namespace App\Libraries;

use InvalidArgumentException;

/**
 * Branch followed by updates and the last loaded remote branch list, stored in
 * writable/update-settings.json so they survive a database restore.
 */
class UpdateSettingsService
{
    private string $path;

    public function __construct(?string $path = null)
    {
        helper('secure_file');
        $this->path = $path ?? WRITEPATH . 'update-settings.json';
    }

    /** Chosen branch, or the configured default when none (or an invalid one) is stored. */
    public function branch(): string
    {
        $branch = (string) (json_file_read($this->path)['branch'] ?? '');

        return self::isValidBranch($branch) ? $branch : config('Puntino')->updateBranch;
    }

    public function setBranch(string $branch): void
    {
        $branch = trim($branch);

        if (! self::isValidBranch($branch)) {
            throw new InvalidArgumentException('That is not a valid branch name.');
        }

        $data           = json_file_read($this->path);
        $data['branch'] = $branch;
        json_file_write($this->path, $data);
    }

    /** @return list<string> */
    public function branches(): array
    {
        return self::clean((array) (json_file_read($this->path)['branches'] ?? []));
    }

    public function setBranches(array $branches): void
    {
        $data             = json_file_read($this->path);
        $data['branches'] = self::clean($branches);
        $data['loadedAt'] = date('Y-m-d H:i');
        json_file_write($this->path, $data);
    }

    /** Git ref-name rules (git check-ref-format), plus no leading "-" so it can never be read as an option. */
    public static function isValidBranch(string $name): bool
    {
        return $name !== ''
            && strlen($name) <= 255
            && $name[0] !== '-'
            && ! preg_match('#[\x00-\x20\x7F~^:?*\[\\\\]|\.\.|//|@\{|^/|/$|\.$|^\.|/\.|\.lock$|\.lock/|^@$#', $name);
    }

    private static function clean(array $branches): array
    {
        $branches = array_values(array_unique(array_filter(array_map('strval', $branches), [self::class, 'isValidBranch'])));
        sort($branches, SORT_NATURAL | SORT_FLAG_CASE);

        return $branches;
    }
}

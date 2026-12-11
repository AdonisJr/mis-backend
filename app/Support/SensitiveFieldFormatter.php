<?php

namespace App\Support;

class SensitiveFieldFormatter
{
    public const MASK_CHARACTER = '•';

    public const SEPARATOR = '-';

    private const VISIBLE_TAIL = 3;

    private const TIN_SHORT_LENGTH = 9;

    private const DIGIT_GROUPS = [
        'tin' => [3, 3, 3, 3],
        'sss_no' => [2, 7, 1],
        'philhealth_no' => [2, 9, 1],
        'pagibig_mid' => [4, 4, 4],
        'bank_account_no' => [],
    ];

    public static function format(string $field, string $digits): string
    {
        $digitGroups = self::DIGIT_GROUPS[$field];

        if ($field === 'tin' && strlen($digits) === self::TIN_SHORT_LENGTH) {
            $digitGroups = [3, 3, 3];
        }

        if ($digitGroups === []) {
            return $digits;
        }

        $groupedParts = [];
        $offset = 0;

        foreach ($digitGroups as $groupLength) {
            $groupedParts[] = substr($digits, $offset, $groupLength);
            $offset += $groupLength;
        }

        return implode(self::SEPARATOR, array_filter($groupedParts, fn (string $part) => $part !== ''));
    }

    public static function mask(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $characters = mb_str_split($value);
        $positionsToKeep = self::findVisiblePositions($characters);

        return implode('', array_map(
            fn (string $character, int $position) => $character === self::SEPARATOR || in_array($position, $positionsToKeep, true) ? $character : self::MASK_CHARACTER,
            $characters,
            array_keys($characters),
        ));
    }

    /**
     * @param  list<string>  $characters
     * @return list<int>
     */
    private static function findVisiblePositions(array $characters): array
    {
        $nonSeparatorPositions = array_keys(array_filter($characters, fn (string $character) => $character !== self::SEPARATOR));

        return array_slice($nonSeparatorPositions, -self::VISIBLE_TAIL);
    }
}

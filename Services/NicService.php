<?php

namespace App\Services;

use Carbon\Carbon;

class NicService
{
    /**
     * Parse a Sri Lankan National Identity Card (NIC) number.
     *
     * Supports both:
     * 1. Old format: 9 digits followed by 'V' or 'X' (e.g. 853401234V, 901234567X)
     * 2. New format: 12 digits (e.g. 198534001234, 200051201234)
     *
     * @param string|null $nic
     * @return array{
     *     is_valid: bool,
     *     nic: ?string,
     *     format: ?string,
     *     year: ?int,
     *     month: ?int,
     *     day: ?int,
     *     date_of_birth: ?string,
     *     gender: ?string,
     *     gender_display: ?string,
     *     age: ?int,
     *     error: ?string
     * }
     */
    public static function parse(?string $nic): array
    {
        $emptyResult = [
            'is_valid'       => false,
            'nic'            => null,
            'format'         => null,
            'year'           => null,
            'month'          => null,
            'day'            => null,
            'date_of_birth'  => null,
            'gender'         => null,
            'gender_display' => null,
            'age'            => null,
            'error'          => 'NIC number is required.',
        ];

        if ($nic === null) {
            return $emptyResult;
        }

        // Clean input: remove whitespace and hyphens, convert to uppercase
        $cleanNic = strtoupper(trim(preg_replace('/[\s\-]/', '', $nic)));

        if ($cleanNic === '') {
            return $emptyResult;
        }

        $length = strlen($cleanNic);
        $year = null;
        $dayOfYear = null;
        $format = null;

        if ($length === 10 && preg_match('/^[0-9]{9}[VX]$/', $cleanNic)) {
            // Old format: 9 digits + V/X
            $format = 'old';
            $year = 1900 + (int)substr($cleanNic, 0, 2);
            $dayOfYear = (int)substr($cleanNic, 2, 3);
        } elseif ($length === 12 && preg_match('/^[0-9]{12}$/', $cleanNic)) {
            // New format: 12 digits
            $format = 'new';
            $year = (int)substr($cleanNic, 0, 4);
            $dayOfYear = (int)substr($cleanNic, 4, 3);
        } else {
            return array_merge($emptyResult, [
                'nic'   => $cleanNic,
                'error' => 'Invalid NIC format. Must be 9 digits followed by V/X (old format) or 12 digits (new format).',
            ]);
        }

        // Gender determination:
        // Day numbers > 500 indicate female; 1 to 500 indicate male.
        $gender = 'male';
        if ($dayOfYear > 500) {
            $gender = 'female';
            $dayOfYear -= 500;
        }

        // In Sri Lanka, the Department of Registration of Persons allocates up to 366 days
        if ($dayOfYear < 1 || $dayOfYear > 366) {
            return array_merge($emptyResult, [
                'nic'    => $cleanNic,
                'format' => $format,
                'error'  => 'Invalid day of year (' . (int)substr($cleanNic, $format === 'old' ? 2 : 4, 3) . ') in NIC.',
            ]);
        }

        // Month allocation per Sri Lankan NIC system (Feb treated as 29 days)
        $daysInMonths = [31, 29, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        $month = 0;
        $remainingDays = $dayOfYear;

        for ($i = 0; $i < 12; $i++) {
            if ($remainingDays <= $daysInMonths[$i]) {
                $month = $i + 1;
                break;
            }
            $remainingDays -= $daysInMonths[$i];
        }

        $day = $remainingDays;

        // If Feb 29 on non-leap year, clamp to Feb 28 to ensure valid calendar date
        if ($month === 2 && $day === 29 && !checkdate(2, 29, $year)) {
            $day = 28;
        }

        $dateOfBirth = sprintf('%04d-%02d-%02d', $year, $month, $day);

        // Calculate age
        $age = null;
        try {
            $birthDate = new \DateTime($dateOfBirth);
            $today = new \DateTime('today');
            $age = $today->diff($birthDate)->y;
        } catch (\Throwable) {
            $age = null;
        }

        return [
            'is_valid'       => true,
            'nic'            => $cleanNic,
            'format'         => $format,
            'year'           => $year,
            'month'          => $month,
            'day'            => $day,
            'date_of_birth'  => $dateOfBirth,
            'gender'         => $gender,
            'gender_display' => ucfirst($gender),
            'age'            => $age,
            'error'          => null,
        ];
    }

    /**
     * Check if the NIC is valid.
     */
    public static function isValid(?string $nic): bool
    {
        return self::parse($nic)['is_valid'];
    }

    /**
     * Get DOB from NIC or null if invalid.
     */
    public static function getDob(?string $nic): ?string
    {
        $res = self::parse($nic);
        return $res['is_valid'] ? $res['date_of_birth'] : null;
    }

    /**
     * Get gender ('male'|'female') from NIC or null if invalid.
     */
    public static function getGender(?string $nic): ?string
    {
        $res = self::parse($nic);
        return $res['is_valid'] ? $res['gender'] : null;
    }

    /**
     * Get age in years from NIC or null if invalid.
     */
    public static function getAge(?string $nic): ?int
    {
        $res = self::parse($nic);
        return $res['is_valid'] ? $res['age'] : null;
    }

    /**
     * Convert an Old NIC format to New NIC format if possible.
     * Old: YYDDDSSSC (e.g. 853401234V) -> New: 19YYDDDS0NNN (e.g. 198534001234)
     */
    public static function toNewFormat(?string $nic): ?string
    {
        $parsed = self::parse($nic);
        if (!$parsed['is_valid']) {
            return null;
        }

        if ($parsed['format'] === 'new') {
            return $parsed['nic'];
        }

        // Old format: 2 digits year + 3 digits days + 4 digits serial/check
        $old = $parsed['nic'];
        $yearPart = substr($old, 0, 2);
        $dayPart  = substr($old, 2, 3);
        $serial   = substr($old, 5, 4); // 4 digits before V/X

        return '19' . $yearPart . $dayPart . '0' . $serial;
    }
}

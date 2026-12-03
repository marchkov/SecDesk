<?php

declare(strict_types=1);

namespace SecDesk\Integrations\Nessus;

/**
 * Editable VLAN suggestions. A VLAN number and a confirmed CIDR are different facts.
 * The same VLAN token in another case, or with a filename suffix, is one label.
 */
final class NetworkLabel
{
    /**
     * @return array{label:string,label_key:string,vlan_id:?int,suggested:bool}
     */
    public static function fromText(string $raw): array
    {
        $trimmed = trim($raw);
        $withoutExt = (string) preg_replace('/\.(csv|txt)$/i', '', $trimmed);
        if (preg_match('/vlan[\s._-]*(\d{1,6})/i', $withoutExt, $match) === 1) {
            $id = (int) $match[1];
            return [
                'label' => 'VLAN' . $id,
                'label_key' => 'vlan' . $id,
                'vlan_id' => $id,
                'suggested' => true,
            ];
        }
        $key = strtolower((string) preg_replace('/[^a-z0-9]+/i', '', $withoutExt));
        if ($key === '') {
            return [
                'label' => 'Unspecified',
                'label_key' => 'unspecified',
                'vlan_id' => null,
                'suggested' => false,
            ];
        }
        $label = $trimmed === '' ? 'Unspecified' : self::clip($withoutExt, 255);
        return [
            'label' => $label,
            'label_key' => substr($key, 0, 191),
            'vlan_id' => null,
            'suggested' => false,
        ];
    }

    /**
     * @return array{label:string,label_key:string,vlan_id:?int,suggested:bool}
     */
    public static function fromFilename(string $filename): array
    {
        $base = basename(str_replace('\\', '/', $filename));
        return self::fromText($base);
    }

    private static function clip(string $value, int $max): string
    {
        if (strlen($value) <= $max) {
            return $value;
        }
        return substr($value, 0, $max);
    }
}

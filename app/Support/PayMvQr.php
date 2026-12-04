<?php

namespace App\Support;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use Throwable;

/**
 * The Maldives national QR ("PayMV QR", Favara) for iruali's bank account, shown where a customer pays by bank
 * transfer. The bank's app gives the account's QR as a picture; what it holds is a line of text in the EMV
 * merchant format: fields of a two-digit tag, a two-digit length and a value, ending in a check value (tag 63).
 * An admin pastes that text once (Admin → Settings → Payment methods). For each order the same text is used
 * with the amount (tag 54) filled in, as the bank app's own "Set amount" does, and the check value worked out
 * again; nothing else is changed. The picture is drawn here: nothing is loaded from another website.
 */
class PayMvQr
{
    /** The text an admin saved, when it is a national QR with a correct check value; else null. */
    public static function saved(): ?string
    {
        $text = trim((string) \App\Models\Setting::get('transfer_qr_payload'));

        return self::valid($text) ? $text : null;
    }

    /** A Favara QR text: its fields read to the end, it ends in the check value, and that value is right. */
    public static function valid(string $text): bool
    {
        $fields = self::fields($text);

        return $fields !== null && str_contains($text, 'mv.favara')
            && ($fields[count($fields) - 1][0] ?? '') === '63'
            && strtoupper($fields[count($fields) - 1][1]) === self::crc(substr($text, 0, -4));
    }

    /**
     * The saved QR text for this amount, or null when none is saved. The amount goes in tag 54 (replacing the
     * "any amount" placeholder), before the country (58) when the text had no amount field.
     */
    public static function forAmount(float $amount): ?string
    {
        $text = self::saved();
        if ($text === null || $amount <= 0) {
            return null;
        }
        $value = number_format($amount, 2, '.', '');
        $out = '';
        $placed = false;
        foreach ((array) self::fields($text) as [$tag, $fieldValue]) {
            if ($tag === '63') {
                break;
            }
            if ($tag === '54') {
                $fieldValue = $value;
                $placed = true;
            } elseif (! $placed && (int) $tag > 54) {
                $out .= '54'.sprintf('%02d', strlen($value)).$value;
                $placed = true;
            }
            $out .= $tag.sprintf('%02d', strlen($fieldValue)).$fieldValue;
        }
        $out .= '6304';

        return $out.self::crc($out);
    }

    /** The QR as a PNG picture in a data: address (it can be saved to the phone's photos), or null. */
    public static function image(string $text, int $scale = 6): ?string
    {
        if (! function_exists('imagecreatetruecolor')) {
            return null;
        }
        try {
            $matrix = Encoder::encode($text, ErrorCorrectionLevel::M())->getMatrix();
            $size = $matrix->getWidth();
            $quiet = 4;
            $side = ($size + 2 * $quiet) * $scale;
            $image = imagecreatetruecolor($side, $side);
            if ($image === false) {
                return null;
            }
            imagefill($image, 0, 0, (int) imagecolorallocate($image, 255, 255, 255));
            $black = (int) imagecolorallocate($image, 0, 0, 0);
            for ($y = 0; $y < $size; $y++) {
                for ($x = 0; $x < $size; $x++) {
                    if ($matrix->get($x, $y) === 1) {
                        imagefilledrectangle($image, ($x + $quiet) * $scale, ($y + $quiet) * $scale, ($x + $quiet + 1) * $scale - 1, ($y + $quiet + 1) * $scale - 1, $black);
                    }
                }
            }
            ob_start();
            imagepng($image);
            $png = (string) ob_get_clean();

            return $png === '' ? null : 'data:image/png;base64,'.base64_encode($png);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * The top-level fields in order, or null when the text does not read cleanly to its end.
     *
     * @return list<array{0: string, 1: string}>|null
     */
    protected static function fields(string $text): ?array
    {
        $fields = [];
        $at = 0;
        $length = strlen($text);
        while ($at < $length) {
            $head = substr($text, $at, 4);
            if (strlen($head) < 4 || ! ctype_digit($head)) {
                return null;
            }
            $size = (int) substr($head, 2);
            if ($at + 4 + $size > $length) {
                return null;
            }
            $fields[] = [substr($head, 0, 2), substr($text, $at + 4, $size)];
            $at += 4 + $size;
        }

        return $fields === [] ? null : $fields;
    }

    /** CRC-16/CCITT-FALSE as four capital hex digits: the check value of the EMV QR format. */
    protected static function crc(string $text): string
    {
        $crc = 0xFFFF;
        foreach (unpack('C*', $text) ?: [] as $byte) {
            $crc ^= $byte << 8;
            for ($i = 0; $i < 8; $i++) {
                $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) & 0xFFFF : ($crc << 1) & 0xFFFF;
            }
        }

        return sprintf('%04X', $crc);
    }
}

<?php

namespace Bersama;

use Illuminate\Validation\Validator as Bawaan;
use ValueError;

/** Aturan bawaan Laravel yang meledak (500) atau salah tafsir untuk nilai JSON bertipe lain, dibuat menolak (422). */
class Validator extends Bawaan
{
    public function validateDigitsBetween($attribute, $value, $parameters)
    {
        return is_scalar($value) && parent::validateDigitsBetween($attribute, $value, $parameters);
    }

    /** `true` lolos aturan bawaan dan menjadi 1: subjek_id true = pegawai #1. */
    public function validateInteger($attribute, $value, array $parameters = [])
    {
        return !is_bool($value) && parent::validateInteger($attribute, $value, $parameters);
    }

    /** Pembanding tanggal (after, before, dst.); format nilainya sendiri ditolak oleh aturan date/date_format. */
    protected function getDateTimeWithOptionalFormat($format, $value)
    {
        try {
            return is_string($value) ? parent::getDateTimeWithOptionalFormat($format, $value) : null;
        } catch (ValueError) {   // byte NUL
            return null;
        }
    }

    protected function getDateTime($value)
    {
        return is_string($value) ? parent::getDateTime($value) : null;
    }
}

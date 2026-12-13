<?php

namespace Bersama;

use Illuminate\Http\Exceptions\HttpResponseException;

/** Hentikan request dengan amplop penolakan, dari kedalaman mana pun: `throw new Tolak('…', 409)`. */
final class Tolak extends HttpResponseException
{
    public function __construct(string $msg, int $code = 422, mixed $data = [])
    {
        parent::__construct(Amplop::buat($msg, $code, $data));
    }
}

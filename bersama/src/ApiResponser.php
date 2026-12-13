<?php

namespace Bersama;

trait ApiResponser
{
    public function response($msg, $code = 200, $data = [])
    {
        return Amplop::buat($msg, (int) $code, $data);
    }
}

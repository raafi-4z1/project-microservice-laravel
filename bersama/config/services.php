<?php

// Secret yang diterima dari Gateway; boleh beberapa (dipisah koma) selama masa rotasi.
return ['accepted_secrets' => env('ACCEPTED_SECRETS', '')];

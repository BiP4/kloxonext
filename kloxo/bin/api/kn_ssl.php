<?php

// KloxoNext - the background part of a certificate request made through the API (KnSsl, lib/html/apiweblib.php)

include_once "lib/html/include.php";

initProgram('admin');

exit(KnSsl::run(isset($argv[1]) ? basename($argv[1]) : '') ? 0 : 1);

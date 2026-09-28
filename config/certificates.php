<?php

return [

    /*
     * The openssl command used to read certificate files this server's PHP
     * cannot open on its own.
     *
     * OpenSSL 3 keeps the older PKCS#12 ciphers in a legacy provider that is
     * not loaded by default, and enabling it in openssl.cnf changes the
     * cryptography of everything else on the machine. The command-line tool
     * can load it for one invocation instead, with nothing else affected,
     * which is how an officer's certificate is converted on upload.
     *
     * Set OPENSSL_BINARY if it is not on the web server's PATH - and note
     * that PATH under php-fpm is usually not the one in your shell.
     */
    'openssl' => env('OPENSSL_BINARY', 'openssl'),

];

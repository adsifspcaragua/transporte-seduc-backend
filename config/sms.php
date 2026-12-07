<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Envio de SMS
    |--------------------------------------------------------------------------
    |
    | Usado pelos codigos de verificacao (entrar com verificacao em duas
    | etapas e redefinir a senha). "log" grava a mensagem no log, para
    | desenvolvimento e demonstracao; "twilio" envia de verdade.
    |
    */

    'driver' => env('SMS_DRIVER', 'log'),

    'log' => [
        'canal' => env('SMS_LOG_CHANNEL', env('LOG_CHANNEL', 'stack')),
    ],

    'twilio' => [
        'sid' => env('TWILIO_SID', ''),
        'token' => env('TWILIO_TOKEN', ''),
        // Numero de envio em formato internacional (+1...) ou Messaging Service SID.
        'remetente' => env('TWILIO_FROM', ''),
    ],

];

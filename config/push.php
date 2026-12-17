<?php

/*
| Web push (lembretes no celular). Gere o par com `php artisan push:vapid` e guarde só no backend.
| A chave pública vai para o navegador; a privada nunca sai do servidor. Trocar o par invalida as
| inscrições existentes (cada aparelho precisa ligar as notificações de novo).
*/

return [
    'vapid' => [
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        // Contato do dono do servidor para os serviços de push (mailto: ou https:)
        'subject' => env('VAPID_SUBJECT', 'mailto:admin@vaultos.app'),
    ],

    // Endereço público desta API usado nos links assinados dos botões da notificação
    // ("Concluir", "Adiar 1h"). O service worker chama esse endereço sem token de sessão.
    'action_base_url' => env('PUSH_ACTION_BASE_URL', env('APP_URL', 'http://localhost')),

    // Validade dos links assinados dos botões
    'action_link_ttl_hours' => 24,

    // Se o agendador atrasar (deploy, reinício), lembretes com até este atraso ainda saem
    'catch_up_minutes' => 30,

    // O servidor faz POST no endpoint informado pelo navegador: só serviços de push conhecidos
    // (Chrome/Android/Edge/Opera/Samsung = FCM, Firefox = Mozilla, Safari = Apple, Windows = WNS).
    'allowed_endpoint_hosts' => [
        'fcm.googleapis.com',
        'android.googleapis.com',
        '.push.services.mozilla.com',
        'push.services.mozilla.com',
        '.push.apple.com',
        '.notify.windows.com',
    ],
];

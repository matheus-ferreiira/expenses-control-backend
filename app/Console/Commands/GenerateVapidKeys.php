<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;
use Throwable;

class GenerateVapidKeys extends Command
{
    protected $signature = 'push:vapid';

    protected $description = 'Gera um par de chaves VAPID para o web push (cole no .env do ambiente; não grava nada)';

    public function handle(): int
    {
        try {
            $keys = VAPID::createVapidKeys();
        } catch (Throwable $e) {
            $this->error('Não consegui gerar as chaves: '.$e->getMessage());
            if (PHP_OS_FAMILY === 'Windows') {
                $this->line('No Windows o OpenSSL do PHP precisa do openssl.cnf: rode com');
                $this->line('OPENSSL_CONF=../.runtime/php84/extras/ssl/openssl.cnf');
            }

            return self::FAILURE;
        }

        $this->line('VAPID_PUBLIC_KEY='.$keys['publicKey']);
        $this->line('VAPID_PRIVATE_KEY='.$keys['privateKey']);
        $this->line('VAPID_SUBJECT=mailto:voce@exemplo.com');
        $this->newLine();
        $this->comment('Trocar o par desliga as notificações de todos os aparelhos (precisam ligar de novo).');

        return self::SUCCESS;
    }
}

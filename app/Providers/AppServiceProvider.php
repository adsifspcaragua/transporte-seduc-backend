<?php

namespace App\Providers;

use App\Models\User;
use App\Services\Presenca\Geocerca\PoliticaGeocerca;
use App\Services\Presenca\Geocerca\PontosFixos;
use App\Services\Sms\EnviadorSms;
use App\Services\Sms\SmsLog;
use App\Services\Sms\SmsTwilio;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // A estrategia de geocerca ainda depende do PO (D01/D02). Regioes ou
        // corredor de rota entram aqui como novas implementacoes.
        $this->app->bind(PoliticaGeocerca::class, fn () => match (config('presenca.geocerca.politica')) {
            'pontos' => new PontosFixos,
            default => throw new InvalidArgumentException('Política de geocerca desconhecida: '.config('presenca.geocerca.politica')),
        });

        $this->app->bind(EnviadorSms::class, fn () => match (config('sms.driver')) {
            'log' => new SmsLog,
            'twilio' => new SmsTwilio(
                (string) config('sms.twilio.sid'),
                (string) config('sms.twilio.token'),
                (string) config('sms.twilio.remetente'),
            ),
            default => throw new InvalidArgumentException('Envio de SMS desconhecido: '.config('sms.driver')),
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Limites por conta, e nao por IP: varios estudantes podem sair pela
        // mesma rede movel. Uma tentativa de presenca sao 3 chamadas (QR,
        // desafio, confirmacao), entao 30/min deixa folga para novas leituras.
        RateLimiter::for('presenca', fn (Request $request) => Limit::perMinute(30)->by('presenca:'.($request->user()?->id ?: $request->ip())));
        // O acesso sem login limita por IP e tambem por CPF: uma rede grande (o
        // campus) nao trava todos, e quem insiste em um CPF para nele.
        RateLimiter::for('acesso-cpf', fn (Request $request) => [
            Limit::perMinute(30)->by('acesso-ip:'.$request->ip()),
            Limit::perMinute(10)->by('acesso-cpf:'.$request->input('cpf')),
        ]);
        RateLimiter::for('dispositivo', fn (Request $request) => Limit::perMinute(10)->by('dispositivo:'.($request->user()?->id ?: $request->ip())));

        // O link de redefinição aponta para o frontend (SPA), não para uma rota web do Laravel.
        ResetPassword::createUrlUsing(function (User $notifiable, string $token) {
            $base = rtrim((string) config('app.frontend_url'), '/');
            $portal = $notifiable->portalDeAcesso();

            return $base.'/reset-password?'.http_build_query([
                'token' => $token,
                'email' => $notifiable->getEmailForPasswordReset(),
                'portal' => $portal,
            ]);
        });
    }
}

<?php

namespace Tests\Feature\Auth;

use App\Services\Sms\EnviadorSms;
use App\Services\Sms\SmsLog;
use App\Services\Sms\SmsTwilio;
use App\Support\Contato;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class EnvioSmsTest extends TestCase
{
    public function test_celular_aceita_formatos_comuns_e_recusa_fixo(): void
    {
        $this->assertSame('12991234567', Contato::celular('(12) 99123-4567'));
        $this->assertSame('12991234567', Contato::celular('+55 12 99123-4567'));
        $this->assertNull(Contato::celular('(12) 3881-1234'));
        $this->assertNull(Contato::celular('99123-4567'));
        $this->assertNull(Contato::celular(null));
        $this->assertSame('(12) 9****-4567', Contato::mascararCelular('12991234567'));
    }

    public function test_driver_vem_da_configuracao(): void
    {
        config(['sms.driver' => 'log']);
        $this->assertInstanceOf(SmsLog::class, app(EnviadorSms::class));

        config(['sms.driver' => 'twilio']);
        $this->assertInstanceOf(SmsTwilio::class, app(EnviadorSms::class));
    }

    public function test_twilio_envia_com_numero_internacional(): void
    {
        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM1'], 201)]);

        (new SmsTwilio('AC123', 'segredo', '+15005550006'))->enviar('12991234567', '123456 é seu código');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.twilio.com/2010-04-01/Accounts/AC123/Messages.json'
            && $request['To'] === '+5512991234567'
            && $request['From'] === '+15005550006'
            && $request['Body'] === '123456 é seu código'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('AC123:segredo')));
    }

    public function test_twilio_sem_credenciais_falha_em_vez_de_fingir_que_enviou(): void
    {
        Http::fake();

        $this->expectException(RuntimeException::class);
        (new SmsTwilio('', '', ''))->enviar('12991234567', 'x');
    }
}

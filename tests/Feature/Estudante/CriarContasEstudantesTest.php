<?php

namespace Tests\Feature\Estudante;

use App\Models\Estudante;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Os estudantes que entraram antes da criacao automatica (importados do UNIBUS 1)
 * ganham o acesso pelo comando. O link de senha so sai com --convite, na troca
 * do sistema.
 */
class CriarContasEstudantesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Notification::fake();
    }

    public function test_simulacao_nao_cria_nada(): void
    {
        Estudante::factory()->create(['situacao' => 'Ativo']);

        $this->artisan('estudantes:criar-contas')->assertSuccessful();

        $this->assertSame(0, User::count());
    }

    public function test_cria_contas_sem_enviar_email_e_aponta_quem_ficou_sem(): void
    {
        $ativo = Estudante::factory()->create(['situacao' => 'Ativo']);
        $inativo = Estudante::factory()->create(['situacao' => 'Inativo']);
        $semEmail = Estudante::factory()->create(['situacao' => 'Ativo', 'email' => '']);

        $this->artisan('estudantes:criar-contas --gravar')
            ->expectsOutputToContain("estudantes {$semEmail->id}")
            ->assertSuccessful();

        $this->assertSame(['estudante'], $ativo->refresh()->user->roleTitles());
        $this->assertNull($inativo->refresh()->user_id, 'Inativo nao usa o portal.');
        $this->assertNull($semEmail->refresh()->user_id);
        Notification::assertNothingSent();

        // Rodar de novo nao duplica.
        $this->artisan('estudantes:criar-contas --gravar')->assertSuccessful();
        $this->assertSame(1, User::count());
    }

    public function test_convite_vai_para_todos_os_ativos_com_conta(): void
    {
        $jaTinha = Estudante::factory()->create(['situacao' => 'Ativo']);
        $this->artisan('estudantes:criar-contas --gravar')->assertSuccessful();
        $novo = Estudante::factory()->create(['situacao' => 'Ativo']);

        $this->artisan('estudantes:criar-contas --gravar --convite')->assertSuccessful();

        Notification::assertSentTo($jaTinha->refresh()->user, ResetPassword::class);
        Notification::assertSentTo($novo->refresh()->user, ResetPassword::class);
        Notification::assertCount(2);
    }
}

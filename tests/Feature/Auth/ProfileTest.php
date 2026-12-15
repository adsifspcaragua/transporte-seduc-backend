<?php

namespace Tests\Feature\Auth;

use App\Jobs\EnviarSms;
use App\Mail\Seguranca\CodigoVerificacaoMail;
use App\Models\CodigoVerificacao;
use App\Models\Estudante;
use App\Models\Instituicao;
use App\Models\Linha;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_requires_an_active_authenticated_account(): void
    {
        $this->getJson('/api/me')->assertUnauthorized();
        $this->patchJson('/api/me', ['name' => 'Novo nome'])->assertUnauthorized();
        $this->putJson('/api/me/password')->assertUnauthorized();

        $inactive = User::factory()->create(['ativo' => false]);
        $this->actingAs($inactive)->patchJson('/api/me', ['name' => 'Novo nome'])->assertForbidden();
        $this->putJson('/api/me/password')->assertForbidden();
    }

    public function test_only_allowed_fields_on_the_authenticated_account_are_updated(): void
    {
        $user = User::factory()->create(['cpf' => '52998224725']);
        $other = User::factory()->create(['cpf' => '111.444.777-35']);

        $this->actingAs($user)->getJson('/api/me')->assertOk()
            ->assertJsonPath('id', $user->id)
            ->assertJsonPath('student_profile', null)
            ->assertJsonMissingPath('password')
            ->assertJsonMissingPath('profile_photo_path');

        $this->patchJson('/api/me', ['name' => '   '])->assertJsonValidationErrors('name');
        $this->patchJson('/api/me', ['matricula' => '300', 'current_password' => 'password'])->assertJsonValidationErrors('matricula');
        $this->patchJson('/api/me', ['data_nascimento' => '2099-01-01'])->assertJsonValidationErrors('data_nascimento');
        $this->patchJson('/api/me', ['cpf' => '11111111111', 'current_password' => 'password'])->assertJsonValidationErrors('cpf');
        $this->patchJson('/api/me', ['cpf' => '11144477735', 'current_password' => 'password'])->assertJsonValidationErrors('cpf');
        $this->patchJson('/api/me', ['email' => $other->email, 'current_password' => 'password'])->assertJsonValidationErrors('email');
        $this->patchJson('/api/me', ['telefone' => '1234512345', 'current_password' => 'password'])->assertJsonValidationErrors('telefone');
        $this->patchJson('/api/me', ['cpf' => '12345678909'])->assertJsonValidationErrors('current_password');

        $this->patchJson('/api/me', [
            'name' => '  Nome atualizado  ',
            'data_nascimento' => '2001-06-07',
            'cpf' => '123.456.789-09',
            'telefone' => '(12) 99999-0000',
            'current_password' => 'password',
            'id' => $other->id,
            'user_id' => $other->id,
            'ativo' => false,
            'role' => 'admin',
            'roles' => ['admin'],
            'permissions' => ['users.write'],
            'password' => 'outra senha',
            'email_verified_at' => now(),
        ])->assertOk()->assertJsonPath('name', 'Nome atualizado')
            ->assertJsonPath('cpf', '12345678909')
            ->assertJsonPath('telefone', '12999990000')
            ->assertJsonPath('data_nascimento', '2001-06-07');

        $updated = $user->fresh();
        $this->assertSame($user->password, $updated->password);
        $this->assertTrue($updated->ativo);
        $this->assertEquals($user->email_verified_at, $updated->email_verified_at);
        $this->assertSame([], $updated->roleTitles());
        $this->assertSame([], $updated->permissionTitles());
        $this->assertSame($other->name, $other->fresh()->name);
        $this->assertSame($user->id, User::porLogin('12345678909')->id);
        $this->actingAs($user->refresh())->getJson('/api/me')->assertOk()->assertJsonPath('name', 'Nome atualizado');
        $this->assertDatabaseHas('registros_auditoria', ['user_id' => $user->id, 'acao' => 'conta.perfil.alterar']);
    }

    public function test_student_details_are_synchronized_and_line_changes_require_review(): void
    {
        $user = User::factory()->create();
        $line = Linha::factory()->create();
        $student = Estudante::factory()->create(['user_id' => $user->id, 'linha_id' => $line->id]);
        $eligible = Instituicao::factory()->create(['linhas_ids' => [$line->id]]);
        $unavailable = Instituicao::factory()->create(['linhas_ids' => []]);

        $this->actingAs($user)->getJson('/api/me')->assertOk()
            ->assertJsonPath('cpf', $student->cpf)
            ->assertJsonPath('telefone', $student->phone)
            ->assertJsonPath('data_nascimento', $student->birth_date)
            ->assertJsonPath('student_profile.instituicao_id', $student->instituicao_id)
            ->assertJsonPath('phone_verification_required', true);

        $this->getJson('/api/me/institutions')->assertOk()->assertJsonPath('0.id', $eligible->id);
        $this->patchJson('/api/me', [
            'instituicao_id' => $unavailable->id,
            'name' => 'N?o deve ser persistido',
            'current_password' => 'password',
        ])->assertJsonValidationErrors('instituicao_id');

        $this->patchJson('/api/me', [
            'name' => 'Estudante atualizado',
            'cpf' => '52998224725',
            'data_nascimento' => '2003-05-06',
            'matricula' => '321',
            'instituicao_id' => $eligible->id,
            'course' => 'Pedagogia',
            'semester' => '3',
            'endereco' => 'Rua Nova, 50',
            'linha_id' => 999,
            'status' => 'Inativo',
            'current_password' => 'password',
        ])->assertOk()->assertJsonPath('matricula', 321)->assertJsonPath('student_profile.course', 'Pedagogia');

        $student->refresh();
        $this->assertSame('Estudante atualizado', $student->name);
        $this->assertSame('52998224725', $student->cpf);
        $this->assertSame($student->cpf, $student->inscricao->cpf);
        $this->assertSame('2003-05-06', $student->inscricao->birth_date);
        $this->assertSame('Rua Nova, 50', $student->inscricao->address);
        $this->assertSame($line->id, $student->linha_id);
        $this->assertSame('Aprovado', $student->status);
        $this->assertSame($eligible->id, $student->inscricao->inscricao_instituicao->instituicao_id);
    }

    public function test_email_and_sms_are_verified_before_any_changes_are_persisted(): void
    {
        Mail::fake();
        Bus::fake([EnviarSms::class]);
        $user = User::factory()->create(['cpf' => '52998224725']);
        $student = Estudante::factory()->create(['user_id' => $user->id, 'email' => $user->email, 'phone' => '12991112222']);
        $resetToken = Password::broker()->createToken($user);
        $this->actingAs($user);
        $contact = ['email' => 'new@example.test', 'telefone' => '12998887777', 'current_password' => 'password'];

        $this->postJson('/api/me/contact/email', $contact)->assertOk();
        $this->postJson('/api/me/contact/telefone', $contact)->assertOk();
        $email = Mail::queued(CodigoVerificacaoMail::class)->sole();
        $sms = Bus::dispatched(EnviarSms::class)->sole();
        $this->assertTrue($email->hasTo($contact['email']));
        $this->assertSame($user->email, $user->fresh()->email);
        $this->assertSame('12991112222', $student->fresh()->phone);
        $this->assertTrue(Password::broker()->tokenExists($user, $resetToken));
        $this->assertMatchesRegularExpression('/^\d{6}/', $sms->mensagem);
        $smsCode = substr($sms->mensagem, 0, 6);
        $invalid = $smsCode === '000000' ? '000001' : '000000';

        $this->patchJson('/api/me', $contact + ['name' => 'Nome novo', 'email_code' => $email->codigo, 'telefone_code' => $invalid])
            ->assertJsonValidationErrors('telefone_code');
        $this->assertSame($user->name, $user->fresh()->name);
        $this->assertDatabaseHas('codigos_verificacao', ['finalidade' => CodigoVerificacao::ALTERAR_TELEFONE, 'tentativas' => 1]);

        $this->patchJson('/api/me', $contact + ['name' => 'Nome novo', 'email_code' => $email->codigo, 'telefone_code' => $smsCode])
            ->assertOk()->assertJsonPath('email', $contact['email'])->assertJsonPath('telefone', $contact['telefone']);
        $this->assertSame($contact['email'], $student->fresh()->inscricao->email);
        $this->assertSame($contact['telefone'], $student->fresh()->phone);
        $this->assertNotNull($user->fresh()->telefone_verificado_em);
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertFalse(Password::broker()->tokenExists($user, $resetToken));
        $this->assertSame(0, CodigoVerificacao::query()->whereNull('usado_em')->count());
    }

    public function test_avatar_validates_upload_and_replaces_and_removes_the_stored_image(): void
    {
        config(['filesystems.default' => 'public']);
        $private = Storage::fake('local');
        $public = Storage::fake('public');
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->postJson('/api/me/avatar', ['avatar' => UploadedFile::fake()->create('doc.svg', 10, 'image/svg+xml')])->assertJsonValidationErrors('avatar');
        $this->postJson('/api/me/avatar', ['avatar' => UploadedFile::fake()->image('large.png')->size(1025)])->assertJsonValidationErrors('avatar');

        $response = $this->postJson('/api/me/avatar', ['avatar' => UploadedFile::fake()->image('photo.png')])->assertOk();
        $version = $response->json('avatar_version');
        $this->assertNotEmpty($version);
        $path = $user->fresh()->profile_photo_path;
        $private->assertExists($path);
        $public->assertMissing($path);
        $this->actingAs($user->refresh())->getJson('/api/me')->assertJsonPath('avatar_version', $version);
        $this->get('/api/me/avatar')->assertOk()->assertHeader('Content-Type', 'image/png');

        $this->postJson('/api/me/avatar', ['avatar' => UploadedFile::fake()->image('new.jpg')])->assertOk();
        $private->assertMissing($path);
        $path = $user->fresh()->profile_photo_path;
        $this->deleteJson('/api/me/avatar')->assertOk()->assertJsonPath('avatar_version', null);
        $private->assertMissing($path);
        $this->actingAs($user->refresh())->get('/api/me/avatar')->assertNotFound();
    }

    public function test_only_other_active_sessions_of_the_authenticated_user_can_be_revoked(): void
    {
        config(['session.driver' => 'database', 'session.lifetime' => 120, 'sanctum.stateful' => ['localhost']]);
        $user = User::factory()->create();
        $other = User::factory()->create();
        $session = app('session')->driver();
        $this->actingAs($user)->withCredentials()->withHeader('Origin', 'http://localhost');
        $response = $this->getJson('/api/me/sessions')->assertOk();
        $current = $response->json('0.reference');
        $response->assertJsonPath('0.current', true);
        $this->withUnencryptedCookie(config('session.cookie'), $response->getCookie(config('session.cookie'), false)->getValue());
        $currentId = $session->getId();

        $rows = ['other-browser' => [$user->id, now()], 'expired' => [$user->id, now()->subDay()], 'foreign' => [$other->id, now()]];
        foreach ($rows as $id => [$owner, $activity]) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $owner, 'payload' => '', 'last_activity' => $activity->timestamp]);
        }
        $reference = fn ($id) => hash_hmac('sha256', $id, config('app.key'));

        $this->getJson('/api/me/sessions')->assertOk()->assertJsonCount(2)->assertJsonPath('0.reference', $current);
        $this->deleteJson('/api/me/sessions/'.$current)->assertUnprocessable();
        $this->deleteJson('/api/me/sessions/'.$reference('foreign'))->assertNotFound();
        $this->deleteJson('/api/me/sessions/'.$reference('other-browser'))->assertNoContent();
        $this->assertDatabaseMissing('sessions', ['id' => 'other-browser']);
        $this->assertDatabaseHas('sessions', ['id' => 'foreign']);
        $this->assertDatabaseHas('sessions', ['id' => $currentId]);
        $this->getJson('/api/me/sessions')->assertOk()->assertJsonCount(1)->assertJsonPath('0.current', true);
    }

    public function test_password_validations_leave_the_existing_credentials_intact(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        foreach ([
            ['incorreta', 'nova senha', 'nova senha', 'current_password'],
            ['password', 'curta', 'curta', 'password'],
            ['password', 'nova senha', 'outra senha', 'password'],
            ['password', 'password', 'password', 'password'],
            ['password', str_repeat('á', 37), str_repeat('á', 37), 'password'],
        ] as [$current, $password, $confirmation, $error]) {
            $this->putJson('/api/me/password', [
                'current_password' => $current,
                'password' => $password,
                'password_confirmation' => $confirmation,
            ])->assertUnprocessable()->assertJsonValidationErrors($error);
        }

        $this->assertTrue(Hash::check('password', $user->fresh()->password));
        $this->putJson('/api/me/password')->assertTooManyRequests();
    }

    public function test_password_change_revokes_old_credentials_only_for_the_authenticated_account(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $user->createToken('existing');
        $other->createToken('existing');
        $resetToken = Password::broker()->createToken($user);
        $password = ' uma nova senha ';

        $this->actingAs($user)->putJson('/api/me/password', [
            'current_password' => 'password',
            'password' => $password,
            'password_confirmation' => $password,
        ])->assertOk()->assertJsonPath('message', 'Senha alterada com sucesso.');

        $this->assertTrue(Hash::check($password, $user->fresh()->password));
        $this->assertFalse(Hash::check('password', $user->fresh()->password));
        $this->assertNotSame($user->getRememberToken(), $user->fresh()->getRememberToken());
        $this->assertFalse(Password::broker()->tokenExists($user, $resetToken));
        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame(1, $other->tokens()->count());
        $this->assertTrue(Hash::check('password', $other->fresh()->password));
        $this->assertDatabaseHas('registros_auditoria', [
            'user_id' => $user->id,
            'acao' => 'conta.senha.alterar',
            'dados' => null,
        ]);
    }
}

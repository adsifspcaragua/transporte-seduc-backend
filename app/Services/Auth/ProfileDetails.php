<?php

namespace App\Services\Auth;

use App\Models\CodigoAcesso;
use App\Models\CodigoVerificacao;
use App\Models\Estudante;
use App\Models\Instituicao;
use App\Models\User;
use App\Services\Auditoria\AuditoriaService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

class ProfileDetails
{
    private const STUDENT_FIELDS = ['matricula', 'endereco', 'instituicao_id', 'course', 'semester'];

    private const STUDENT_COPY = [
        'name' => 'name',
        'email' => 'email',
        'cpf' => 'cpf',
        'telefone' => 'phone',
        'data_nascimento' => 'birth_date',
        'endereco' => 'address',
    ];

    public function __construct(
        private readonly AuditoriaService $audit,
        private readonly CodigoVerificacaoService $codes,
    ) {}

    public function present(User $user): array
    {
        $user->loadMissing('estudante.inscricao.inscricao_instituicao', 'estudante.instituicao');
        $student = $user->estudante;
        $academic = $student?->inscricao?->inscricao_instituicao;

        return [
            ...$user->only(['id', 'name', 'email', 'ativo', 'created_at', 'updated_at']),
            'cpf' => $student?->cpf ?? $user->cpf,
            'telefone' => $user->telefone ?? $student?->phone,
            'data_nascimento' => $student?->birth_date ?? $user->data_nascimento,
            'matricula' => $student ? $user->matricula : null,
            'avatar_version' => $user->profile_photo_path ? hash('sha256', $user->profile_photo_path) : null,
            'phone_verification_required' => $this->requiresPhoneVerification($user, $student),
            'student_profile' => $student ? [
                'instituicao_id' => $student->instituicao_id,
                'instituicao' => $student->instituicao?->name,
                'endereco' => $student->address,
                'can_edit_academic_details' => $student->inscricao !== null,
                'course' => $academic?->course,
                'semester' => $academic?->semester,
            ] : null,
            'roles' => $user->roleTitles(),
            'permissions' => $user->permissionTitles(),
            'portal' => $user->portalDeAcesso(),
        ];
    }

    public function institutions(User $user): array
    {
        $student = $user->estudante;
        if (! $student?->inscricao_id || ! $student->linha_id) {
            return [];
        }

        return Instituicao::query()->orderBy('name')->get(['id', 'name', 'linhas_ids'])
            ->filter(fn (Instituicao $institution) => $this->servesLine($institution, $student))
            ->map->only(['id', 'name'])->values()->all();
    }

    public function sendCode(User $authenticated, string $field, string $destination, string $password): array
    {
        return DB::transaction(function () use ($authenticated, $field, $destination, $password) {
            $user = $this->lockAccount($authenticated);
            $student = $user->estudante;
            $this->requirePassword($user, $password);
            $current = $this->present($user);

            if ($destination === $current[$field]) {
                throw ValidationException::withMessages([$field => 'Informe um contato diferente do atual.']);
            }
            if ($field === 'email') {
                $this->checkUnique($user, $student, 'email', $destination);
            }

            $purpose = $this->purpose($field);
            $record = $this->codes->recente($user, $purpose);
            if ($record && $record->destino !== $destination) {
                throw ValidationException::withMessages([$field => 'Aguarde um minuto para solicitar um código para outro contato.']);
            }
            if (! $record && $this->codes->excedeuLimite($user, $purpose)) {
                abort(429, 'Limite de envios atingido. Tente mais tarde.');
            }

            $record ??= $this->codes->emitir($user, $purpose, $field === 'email' ? CodigoVerificacao::EMAIL : CodigoVerificacao::SMS, $destination);

            return $this->codes->resumo($record);
        });
    }

    public function update(User $authenticated, array $data): array
    {
        try {
            $result = DB::transaction(function () use ($authenticated, $data) {
                $user = $this->lockAccount($authenticated);
                $student = $user->estudante()->lockForUpdate()->first();
                $registration = $student?->inscricao()->lockForUpdate()->first();
                $user->setRelation('estudante', $student);
                $student?->setRelation('inscricao', $registration);
                $current = $this->present($user);
                $current += $current['student_profile'] ?? [];
                $changes = Arr::only($data, [...array_keys(self::STUDENT_COPY), ...self::STUDENT_FIELDS]);
                $changes = array_filter($changes, fn ($value, $key) => (string) $value !== (string) ($current[$key] ?? ''), ARRAY_FILTER_USE_BOTH);

                if (! $student && ($fields = Arr::only($changes, self::STUDENT_FIELDS))) {
                    throw ValidationException::withMessages(array_fill_keys(array_keys($fields), 'Este campo exige vínculo estudantil.'));
                }
                if (! $registration && ($fields = Arr::only($changes, ['instituicao_id', 'course', 'semester']))) {
                    throw ValidationException::withMessages(array_fill_keys(array_keys($fields), 'Solicite a correção pelo atendimento ou recadastro.'));
                }

                if (Arr::only($changes, ['cpf', 'email', 'telefone', ...self::STUDENT_FIELDS])) {
                    $this->requirePassword($user, $data['current_password'] ?? '');
                }
                if (isset($changes['cpf']) && ! $this->validCpf($changes['cpf'])) {
                    throw ValidationException::withMessages(['cpf' => 'Informe um CPF válido.']);
                }
                foreach (Arr::only($changes, ['cpf', 'email']) as $field => $value) {
                    $this->checkUnique($user, $student, $field, $value);
                }
                if (isset($changes['instituicao_id']) && ! $this->servesLine(Instituicao::findOrFail($changes['instituicao_id']), $student)) {
                    throw ValidationException::withMessages(['instituicao_id' => 'Esta instituição exige revisão da linha pelo recadastro ou atendimento.']);
                }

                $verified = [];
                $errors = [];
                foreach (Arr::only($changes, ['email', 'telefone']) as $field => $value) {
                    if ($field === 'telefone' && ! $this->requiresPhoneVerification($user, $student)) {
                        continue;
                    }
                    $record = $this->codes->pendente($user, $this->purpose($field));
                    $code = $data[$field.'_code'] ?? '';
                    if (! $record || $record->destino !== $value || ! $code || ! $this->codes->verificar($record, $code)) {
                        $errors[$field.'_code'] = 'Solicite e informe um código válido para o novo contato.';

                        continue;
                    }
                    $verified[$field] = $record;
                }
                if ($errors) {
                    return ['errors' => $errors];
                }

                foreach ($verified as $record) {
                    $record->update(['usado_em' => now()]);
                }
                if ($changes) {
                    $this->persist($user, $student, $changes, $verified);
                }

                return ['profile' => $this->present($user->refresh())];
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            $errors = array_fill_keys(array_keys(Arr::only($data, ['cpf', 'email'])), 'Este dado já está cadastrado.');
            if (! $errors) {
                throw $exception;
            }
            throw ValidationException::withMessages($errors);
        }
        if (isset($result['errors'])) {
            throw ValidationException::withMessages($result['errors']);
        }

        return $result['profile'];
    }

    private function persist(User $user, ?Estudante $student, array $changes, array $verified): void
    {
        $account = Arr::only($changes, ['name', 'email', 'cpf', 'telefone', 'data_nascimento', 'matricula']);
        $previousEmail = $user->email;
        if (isset($verified['email'])) {
            $account['email_verified_at'] = now();
            Password::broker()->deleteToken($user);
        }
        if (isset($changes['telefone'])) {
            $account['telefone_verificado_em'] = isset($verified['telefone']) ? now() : null;
        }
        if ($student && (isset($changes['cpf']) || isset($changes['email']))) {
            CodigoAcesso::whereIn('cpf', array_unique([$student->cpf, $changes['cpf'] ?? $student->cpf]))->delete();
        }

        if ($account) {
            $user->forceFill($account)->save();
        }
        if ($student) {
            $copies = [];
            foreach (Arr::only($changes, array_keys(self::STUDENT_COPY)) as $field => $value) {
                $copies[self::STUDENT_COPY[$field]] = $value;
            }
            $student->update($copies + Arr::only($changes, ['instituicao_id']));
            $student->inscricao?->update($copies);
            $academic = Arr::only($changes, ['instituicao_id', 'course', 'semester']);
            if ($academic) {
                $student->inscricao->inscricao_instituicao()->updateOrCreate(
                    ['inscricao_id' => $student->inscricao_id],
                    $academic + ['instituicao_id' => $student->instituicao_id],
                );
            }
        }
        if (isset($verified['email']) && $previousEmail !== $user->email) {
            Password::broker()->deleteToken($user);
        }
        $this->audit->registrar($user, 'conta.perfil.alterar', $user, ['campos' => array_keys($changes)]);
    }

    private function checkUnique(User $user, ?Estudante $student, string $field, string $value): void
    {
        foreach (['users' => $user->id, 'estudantes' => $student?->id, 'inscricoes' => $student?->inscricao_id] as $table => $id) {
            $query = DB::table($table)->when($id !== null, fn ($query) => $query->where('id', '!=', $id));
            if ($field === 'cpf') {
                $query->whereRaw("REPLACE(REPLACE(cpf, '.', ''), '-', '') = ?", [$value]);
            } else {
                $query->whereRaw('LOWER(email) = ?', [$value]);
            }

            if ($query->exists()) {
                throw ValidationException::withMessages([$field => 'Este dado já está cadastrado.']);
            }
        }
    }

    private function validCpf(string $cpf): bool
    {
        if (count(array_unique(str_split($cpf))) === 1) {
            return false;
        }
        foreach ([9, 10] as $length) {
            $sum = 0;
            for ($i = 0; $i < $length; $i++) {
                $sum += (int) $cpf[$i] * ($length + 1 - $i);
            }
            if ($sum * 10 % 11 % 10 !== (int) $cpf[$length]) {
                return false;
            }
        }

        return true;
    }

    private function lockAccount(User $authenticated): User
    {
        $user = User::query()->lockForUpdate()->findOrFail($authenticated->id);
        abort_unless($user->ativo, 403);

        return $user;
    }

    private function requirePassword(User $user, string $password): void
    {
        if (! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages(['current_password' => 'Informe a senha atual da conta.']);
        }
    }

    private function requiresPhoneVerification(User $user, ?Estudante $student): bool
    {
        return $student !== null || $user->mfa_canal === CodigoVerificacao::SMS || $user->telefone_verificado_em !== null;
    }

    private function purpose(string $field): string
    {
        return $field === 'email' ? CodigoVerificacao::ALTERAR_EMAIL : CodigoVerificacao::ALTERAR_TELEFONE;
    }

    private function servesLine(Instituicao $institution, Estudante $student): bool
    {
        return $student->linha_id && in_array((int) $student->linha_id, array_map('intval', $institution->linhas_ids ?? []), true);
    }
}

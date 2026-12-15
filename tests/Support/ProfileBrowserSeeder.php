<?php

namespace Tests\Support;

use App\Models\Estudante;
use App\Models\Instituicao;
use App\Models\Linha;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ProfileBrowserSeeder extends Seeder
{
    public function run(): void
    {
        $database = DB::connection();
        if ($database->getDriverName() !== 'sqlite' || ! str_starts_with(basename($database->getDatabaseName()), 'unibus-perfil-test-')) {
            throw new RuntimeException('Use um arquivo SQLite descartável com prefixo unibus-perfil-test-.');
        }

        $this->call(RolePermissionSeeder::class);

        $admin = User::factory()->create([
            'name' => 'Pessoa de Teste',
            'cpf' => '52998224725',
            'email' => 'perfil@example.test',
        ]);
        $admin->roles()->attach(Role::whereTitle('admin')->firstOrFail());

        $student = User::factory()->create([
            'name' => 'Estudante de Teste',
            'cpf' => '11144477735',
            'email' => 'estudante@example.test',
        ]);
        $student->roles()->attach(Role::whereTitle('estudante')->firstOrFail());

        $line = Linha::factory()->create();
        $institution = Instituicao::factory()->create([
            'name' => 'Instituição Inicial',
            'linhas_ids' => [$line->id],
        ]);
        Instituicao::factory()->create([
            'name' => 'Instituição Compatível',
            'linhas_ids' => [$line->id],
        ]);

        $record = Estudante::factory()->create([
            'name' => $student->name,
            'email' => $student->email,
            'cpf' => $student->cpf,
            'phone' => '12991112222',
            'linha_id' => $line->id,
            'instituicao_id' => $institution->id,
            'user_id' => $student->id,
        ]);
        $record->inscricao->update($record->only(['name', 'email', 'cpf', 'phone', 'birth_date', 'address']));
        $record->inscricao->inscricao_instituicao()->create([
            'instituicao_id' => $institution->id,
            'course' => 'Pedagogia',
            'semester' => '2',
        ]);
    }
}

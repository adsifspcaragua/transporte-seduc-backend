<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Auditoria\AuditoriaService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ProfileAvatar
{
    public function __construct(private readonly AuditoriaService $audit) {}

    public function show(User $user): StreamedResponse
    {
        $disk = Storage::disk('local');
        $path = $user->profile_photo_path;
        abort_unless($this->managed($path) && $disk->exists($path), 404);

        return $disk->response($path, null, [
            'Content-Type' => str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function replace(User $authenticated, ?UploadedFile $file): User
    {
        $path = $file?->store('profile-avatars', 'local');
        abort_if($path === false, 503, 'Não foi possível armazenar a foto. Tente novamente.');

        try {
            [$user, $previous] = DB::transaction(function () use ($authenticated, $path) {
                $user = User::query()->lockForUpdate()->findOrFail($authenticated->id);
                abort_unless($user->ativo, 403);
                $previous = $user->profile_photo_path;
                if ($previous !== $path) {
                    $user->forceFill(['profile_photo_path' => $path])->save();
                    $this->audit->registrar($user, $path ? 'conta.avatar.alterar' : 'conta.avatar.remover', $user);
                }

                return [$user, $previous];
            }, 3);
        } catch (Throwable $exception) {
            $this->delete($path);
            throw $exception;
        }
        $this->delete($previous);

        return $user;
    }

    private function managed(?string $path): bool
    {
        return $path !== null && str_starts_with($path, 'profile-avatars/');
    }

    private function delete(?string $path): void
    {
        if ($this->managed($path)) {
            try {
                Storage::disk('local')->delete($path);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }
}

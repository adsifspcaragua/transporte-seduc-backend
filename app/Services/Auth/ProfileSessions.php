<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Auditoria\AuditoriaService;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProfileSessions
{
    public function __construct(private readonly AuditoriaService $auditoria) {}

    public function list(Request $request): array
    {
        $current = $this->current($request);
        $sessions = $this->active($request->user())->latest('last_activity')->get()
            ->keyBy('id');
        if (! $sessions->has($current)) {
            $sessions->put($current, (object) [
                'id' => $current,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'last_activity' => now()->timestamp,
            ]);
        }

        return $sessions->map(fn ($session) => [
            'reference' => $this->reference($session->id),
            'current' => $session->id === $current,
            'agent' => $session->user_agent,
            'ip' => $session->ip_address,
            'last_activity' => $session->last_activity,
        ])->sortByDesc('current')->values()->all();
    }

    public function revoke(Request $request, string $reference): void
    {
        $current = $this->current($request);
        abort_if(hash_equals($this->reference($current), $reference), 422, 'A sessão atual não pode ser revogada por esta ação.');

        $others = $this->active($request->user())->where('id', '!=', $current);
        $id = (clone $others)->pluck('id')->first(fn ($id) => hash_equals($this->reference($id), $reference));
        abort_if($id === null, 404, 'Sessão não encontrada.');

        if ($others->where('id', $id)->delete()) {
            $this->auditoria->registrar($request->user(), 'conta.sessao.revogar', $request->user());
        }
    }

    private function current(Request $request): string
    {
        abort_unless(config('session.driver') === 'database' && $request->hasSession() && auth('web')->check(), 409,
            'O gerenciamento de sessões requer uma sessão web com armazenamento em banco.');

        return $request->session()->getId();
    }

    private function active(User $user): Builder
    {
        return DB::connection(config('session.connection'))->table(config('session.table'))
            ->where('user_id', $user->id)
            ->where('last_activity', '>=', now()->subMinutes((int) config('session.lifetime'))->timestamp);
    }

    private function reference(string $id): string
    {
        return hash_hmac('sha256', $id, (string) config('app.key'));
    }
}

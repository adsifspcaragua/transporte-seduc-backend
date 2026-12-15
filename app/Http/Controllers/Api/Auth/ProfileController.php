<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ChangePasswordRequest;
use App\Http\Requests\Auth\UpdateProfileRequest;
use App\Services\Auth\ProfileAvatar;
use App\Services\Auth\ProfileDetails;
use App\Services\Auth\ProfileService;
use App\Services\Auth\ProfileSessions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProfileController extends Controller
{
    public function __construct(
        private readonly ProfileService $profile,
        private readonly ProfileDetails $details,
        private readonly ProfileAvatar $avatar,
        private readonly ProfileSessions $sessions,
    ) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json($this->details->present($request->user()));
    }

    public function update(UpdateProfileRequest $request): JsonResponse
    {
        return response()->json($this->details->update($request->user(), $request->validated()));
    }

    public function sendContactCode(UpdateProfileRequest $request, string $field): JsonResponse
    {
        $request->validate([$field => 'required', 'current_password' => 'required']);
        $data = $request->validated();

        return response()->json($this->details->sendCode($request->user(), $field, $data[$field], $data['current_password']));
    }

    public function institutions(Request $request): JsonResponse
    {
        return response()->json($this->details->institutions($request->user()));
    }

    public function showAvatar(Request $request): StreamedResponse
    {
        return $this->avatar->show($request->user());
    }

    public function uploadAvatar(Request $request): JsonResponse
    {
        $data = $request->validate([
            'avatar' => ['required', 'image', 'mimes:jpg,jpeg,png', 'max:1024', 'dimensions:max_width=4096,max_height=4096'],
        ], [
            'avatar.*' => 'Selecione uma imagem JPG ou PNG de até 1 MB e 4096 × 4096 pixels.',
        ]);

        return response()->json($this->details->present($this->avatar->replace($request->user(), $data['avatar'])));
    }

    public function removeAvatar(Request $request): JsonResponse
    {
        return response()->json($this->details->present($this->avatar->replace($request->user(), null)));
    }

    public function sessions(Request $request): JsonResponse
    {
        return response()->json($this->sessions->list($request));
    }

    public function revokeSession(Request $request, string $reference): Response
    {
        $this->sessions->revoke($request, $reference);

        return response()->noContent();
    }

    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        $webSession = $request->hasSession() && auth('web')->check();
        $this->profile->changePassword(
            $request->user(),
            $request->validated('current_password'),
            $request->validated('password'),
            $webSession ? $request->session()->getId() : null,
        );

        if ($webSession) {
            $request->session()->regenerate(true);
        }

        return response()->json(['message' => 'Senha alterada com sucesso.']);
    }
}

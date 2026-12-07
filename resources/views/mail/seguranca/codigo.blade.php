<x-mail::message>
# Seu código de verificação

Use o código abaixo para {{ $acao }} no transporte universitário:

<x-mail::panel>
**{{ $codigo }}**
</x-mail::panel>

O código vale por {{ $validadeMinutos }} minutos e só pode ser usado uma vez. Não o compartilhe com ninguém, nem com a equipe do transporte.

Se não foi você quem pediu, ignore este e-mail e, se puder, troque a sua senha.

Atenciosamente,<br>
Transporte Universitário — SEDUC Caraguatatuba
</x-mail::message>

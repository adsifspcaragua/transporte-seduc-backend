# SIGTU — Sistema de Gestão de Transporte Universitário (Backend)

API REST em **Laravel** que gerencia o transporte universitário atendido pela
**Secretaria de Educação (SEDUC) de Caraguatatuba**. Este é o **backend** do SIGTU,
desenvolvido no componente curricular de **Engenharia de Software** do
**IFSP – Câmpus Caraguatatuba**, em substituição ao sistema legado **UNIBUS**.

A API cobre o domínio de inscrições e recadastro de estudantes, instituições de ensino,
cursos, linhas de transporte e a área administrativa, com autenticação via tokens e
controle de acesso baseado em papéis (RBAC).

---

## Stack tecnológica

| Camada | Tecnologia |
|---|---|
| Linguagem | **PHP 8.4** |
| Framework | **Laravel 13** |
| Autenticação | **Laravel Sanctum** (sessão e tokens) |
| Monitoramento | **Laravel Pulse** |
| Documentação da API | **Scribe** (`knuckleswtf/scribe`) |
| Testes | **PHPUnit** + **Infection** (mutation testing) |
| Padronização de código | **Laravel Pint** |
| Banco de dados | **MySQL** |
| Build de assets | **Vite** + Tailwind CSS |

---

## Pré-requisitos

- **PHP 8.4+** (com as extensões padrão do Laravel; os pacotes do Symfony 8 exigem essa versão)
- **Composer**
- **MySQL**
- **Node.js** (para o Vite / build de assets)

---

## Instalação

### 1. Clonar o repositório

```bash
git clone https://github.com/adsifspcaragua/transporte-seduc-backend.git
cd transporte-seduc-backend
```

### 2. Instalar as dependências PHP

```bash
composer install
```

### 3. Criar o arquivo de ambiente

```bash
cp .env.example .env
```

### 4. Gerar a chave da aplicação

```bash
php artisan key:generate
```

### 5. Configurar o banco de dados no `.env`

O padrão já é **MySQL** com a base **`transporte`**. Ajuste as credenciais conforme
o seu ambiente:

```dotenv
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=transporte
DB_USERNAME=root
DB_PASSWORD=
```

> Crie a base de dados `transporte` no MySQL antes de rodar as migrations.

### 6. Rodar as migrations

```bash
php artisan migrate
```

### 7. Popular o banco com dados iniciais (seeders)

```bash
php artisan db:seed
```

### 8. Criar o link simbólico de storage

```bash
php artisan storage:link
```

### 9. Subir o servidor de desenvolvimento

```bash
php artisan serve
```

A API ficará disponível em `http://127.0.0.1:8000`.

### Atalhos do Composer

O `composer.json` já traz dois scripts utilitários:

- **`composer setup`** — instala dependências, cria o `.env` (se não existir),
  gera a chave, roda as migrations (`--force`), instala os pacotes do front
  (`npm install`) e faz o build (`npm run build`).

  ```bash
  composer setup
  ```

- **`composer dev`** — sobe, em paralelo, o servidor (`php artisan serve`), a fila
  (`queue:listen`), os logs (`php artisan pail`) e o Vite (`npm run dev`).

  ```bash
  composer dev
  ```

> O `composer setup` **não** roda `db:seed` nem `storage:link` — execute esses
> passos separadamente quando necessário.

### E-mails de teste (Mailpit)

Os avisos de frequência são enviados por e-mail. Em desenvolvimento eles vão
para o **[Mailpit](https://mailpit.axllent.org/)**, um receptor local e gratuito
que captura tudo sem entregar a ninguém:

1. Baixe o binário em <https://github.com/axllent/mailpit/releases> (no Windows,
   `mailpit-windows-amd64.zip`) e rode:

   ```bash
   mailpit --listen 127.0.0.1:8025 --smtp 127.0.0.1:1025
   ```

2. O `.env.example` já aponta para ele (`MAIL_MAILER=smtp`, porta `1025`).
3. Abra a caixa de entrada em <http://127.0.0.1:8025>.

Os e-mails saem pela **fila** (`QUEUE_CONNECTION=database`), então é preciso um
worker rodando. O `composer dev` já sobe um; rodando só o `php artisan serve`,
use também:

```bash
php artisan queue:work
```

> Os testes de upload geram imagens falsas e precisam da extensão **GD** do PHP
> habilitada (`extension=gd` no `php.ini`).

---

## Usuários de teste

Após `php artisan db:seed`, estes usuários ficam disponíveis (senha **`12345678`** para todos):

| E-mail | Perfil | Senha |
|---|---|---|
| `admin@example.com` | **admin** | `12345678` |
| `user@example.com` | **operador** | `12345678` |
| `motorista@example.com` | **motorista** (Linha Centro e Linha Noturna) | `12345678` |
| `estudante@example.com` | **estudante** (ligado a um estudante ativo da Linha Centro) | `12345678` |

---

## Presença por QR Code

O estudante registra a própria presença lendo o QR fixo da van, com o navegador
previamente autorizado (chave ECDSA P-256), dentro da janela de horário e da
geocerca — sem depender do motorista. O desenho, as decisões em aberto com o PO
e o que já foi implementado estão no [`ROADMAP.md`](ROADMAP.md) (seção 18).

- Parâmetros (janela, precisão, raio máximo, retenção) ficam em
  `config/presenca.php` e nas variáveis `PRESENCA_*` do `.env.example`.
- O `db:seed` cria uma van por linha e mostra no terminal a URL do QR de cada
  uma. O token só aparece quando é gerado; para ver de novo, rotacione o QR
  (`POST /api/veiculos/{id}/qr`). Pontos e raios do seeder são fictícios.
- As viagens do dia são geradas sob demanda, mas o agendador também as gera
  com antecedência e limpa desafios vencidos. Em desenvolvimento:

  ```bash
  php artisan schedule:work
  ```

- **Conta do estudante:** `POST /api/estudantes/{id}/conta` cria o login e envia
  o link para ele definir a senha. `POST /api/users` continua só para a equipe.
- **Sem conexão:** o portal guarda um comprovante assinado no celular e o envia
  depois (`POST /api/presencas/offline`). Ele entra na fila de revisão da gestão;
  nunca vira presença sozinho. Detalhes na seção 18.6 do `ROADMAP.md`.
- **Horários:** a fonte é `horarios_viagem`. `departure_time` e `return_time` da
  linha são um espelho: alterar um lado atualiza o outro.

### Implantar em um ambiente que já tem dados

```bash
php artisan migrate
php artisan db:seed --class=RolePermissionSeeder   # permissões novas
php artisan presenca:carga-inicial --vans          # horários e vans que faltam
```

A carga pode rodar de novo, porque só cria o que falta, e mostra as linhas ainda
sem van ou sem ponto de embarque. Sem `--vans`, nenhuma van é criada. Guarde as
URLs de QR exibidas: elas só aparecem uma vez. O `RolePermissionSeeder` refaz as
permissões dos perfis padrão, então ajustes manuais nesses perfis precisam ser
reaplicados.

## Acesso do estudante sem login

O CPF sozinho não dá acesso a nada: ele dispara um código de 6 dígitos para o
e-mail do cadastro, e os dados e o token só saem com esse código.

| Etapa | Área do estudante | Recadastro |
|---|---|---|
| Informar o CPF | `POST /api/area-estudante/acesso` | `POST /api/reecadastro/consulta` |
| Confirmar o código | `POST /api/area-estudante/acesso/verificar` | `POST /api/reecadastro/consulta/verificar` |

O código vale 10 minutos, aceita 5 tentativas e é limitado a 5 envios por hora
para cada CPF. O e-mail sai pela fila, então é preciso um worker rodando.

Quem não tem mais acesso ao e-mail cadastrado procura o atendimento, que confere
a identidade e corrige o endereço, com justificativa registrada na auditoria:

- `PATCH /api/estudantes/{id}/email` (permissão `estudantes.write`)
- `PATCH /api/inscricoes/{id}/email` (permissão `inscricoes.analise`)

O e-mail da conta do estudante acompanha o do cadastro, e códigos e links de senha
enviados ao endereço antigo deixam de valer.

## Verificação em duas etapas e senha por código

Qualquer conta pode ligar a verificação em duas etapas: o login passa a pedir,
além da senha, um código de 6 dígitos enviado por **e-mail** ou **SMS**.

| Ação | Rota |
|---|---|
| Login (sessão ou token) | `POST /api/login` ou `POST /api/auth/token`: com a verificação ligada, responde **202** com `mfa_requerido` e `data.desafio_id`, sem sessão nem token |
| Concluir o login | `POST /api/auth/mfa/verificar` (`desafio_id`, `codigo`): devolve o mesmo que o login pedido |
| Reenviar o código | `POST /api/auth/mfa/reenviar` (`desafio_id`) |
| Ver a situação | `GET /api/me/mfa` |
| Ligar | `POST /api/me/mfa` (`canal`, `password`, `telefone` para SMS) e `POST /api/me/mfa/confirmar` (`codigo`) |
| Desligar | `DELETE /api/me/mfa` (`password`) |
| Gestão desliga (perdeu o celular) | `PATCH /api/users/{id}/mfa/desativar` (`motivo`, permissão `users.write`) |
| Pedir código de senha | `POST /api/password/codigo` (`login` = e-mail ou CPF, `canal` = `email` ou `sms`) |
| Trocar a senha com o código | `POST /api/password/codigo/redefinir` (`login`, `codigo`, `password`, `password_confirmation`) |

- Os códigos seguem as regras do acesso por CPF: valem 10 minutos, aceitam 5
  tentativas, um novo pedido em menos de 1 minuto não reenvia e há no máximo 5
  envios por hora para cada finalidade.
- O SMS vai para o celular confirmado na conta. Para estudante, sem celular
  confirmado, vale o celular do cadastro. Ligar por SMS confirma o número.
- Pedir código de senha responde sempre igual, exista ou não a conta. Trocar a
  senha (por código ou pelo link) encerra os tokens de acesso da conta.
- O link por e-mail (`/api/password/email`) continua funcionando.
- **Envio de SMS:** `SMS_DRIVER=log` grava a mensagem no log (desenvolvimento e
  demonstração). Para enviar de verdade, use `SMS_DRIVER=twilio` com
  `TWILIO_SID`, `TWILIO_TOKEN` e `TWILIO_FROM`. E-mail e SMS saem pela fila.

---

## Testes

A suíte usa **MySQL** (`transporte_test`, configurado em `phpunit.xml`), recriado a cada
execução via `RefreshDatabase`.

```bash
php artisan test
# ou
composer test
```

O projeto também usa **Infection** para **teste de mutação** (configurado em
`infection.json5`), que semeia defeitos no código e mede o *Mutation Score Indicator* (MSI):

```bash
# Requer um driver de cobertura (pcov ou xdebug)
vendor/bin/infection --threads=max --show-mutations
```

> Detalhes da estratégia de testes (funcional, estrutural e de mutação) estão em
> [`tests/README.md`](tests/README.md).

---

## Documentação da API

A documentação é gerada pelo **Scribe**. Para (re)gerar:

```bash
php artisan scribe:generate
```

Depois, acesse a documentação interativa em:

```
http://127.0.0.1:8000/docs
```

> Também ficam disponíveis a coleção Postman (`/docs.postman`) e a especificação
> OpenAPI (`/docs.openapi`). As rotas protegidas exigem o cabeçalho
> `Authorization: Bearer TOKEN`, obtido em `POST /api/auth/token`.

---

## Equipe

| Área | Integrante | GitHub |
|---|---|---|
| Frontend | Hyan Ferreira | [@HyanFerreira](https://github.com/HyanFerreira) |
| Frontend | Murillo Diogo | [@mrllmoreira](https://github.com/mrllmoreira) |
| Backend | Mauricio Roseo | [@MauricioRoseo](https://github.com/MauricioRoseo) |
| Backend | Luan Ibanhez | [@luaniban](https://github.com/luaniban) |
| Backend | Eduarda Gonçalves | [@edualnd](https://github.com/edualnd) |
| UX/UI | Emerson Soares | [@emersonsoasilva](https://github.com/emersonsoasilva) |
| POO | Robert Cortez Rudi | [@Robert-Cortez-Rudi](https://github.com/Robert-Cortez-Rudi) |

---

## Licença

Este projeto está licenciado sob a **GNU General Public License v3.0 (GPLv3)**.
Consulte o arquivo [LICENSE](LICENSE) para o texto completo.

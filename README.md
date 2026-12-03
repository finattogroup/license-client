# Finatto License Client

Pacote Laravel para o SteerSync saber se um ambiente (workspace) tem acesso. O financeiro decide; o pacote
guarda a última resposta válida e obedece. **Falta de informação nunca bloqueia: só bloqueia um "não" válido, já guardado.**

## Instalar

```sh
composer require finatto/license-client
php artisan migrate
```

O pacote registra sozinho a migration, os comandos e o agendamento de `access:sync` (a cada 10 minutos).
O agendador do Laravel (`schedule:run`) precisa estar rodando.

## Configurar

No `boot` do `AppServiceProvider`. O endereço vem do `config/` ou do `.env`, nunca escrito no código
(`config('services.financeiro.url')`, lendo `FINANCEIRO_URL`). Exemplo para o SteerSync:

```php
use App\Models\Workspace;
use Finatto\LicenseClient\Facades\FinattoAccess;

FinattoAccess::configure(
    url: config('services.financeiro.url'),            // sem a variável, o pacote só não consulta
    owner: Workspace::class,                           // o model do ambiente
    name: 'nome',                                      // atributo com o nome do ambiente
    report: fn (Workspace $workspace): array => [      // opcional: números de uso para o financeiro
        // Veiculo usa SoftDeletes: os excluídos já ficam de fora.
        'vehicles_active' => $workspace->veiculos()->where('status', 'A')->count(),
        'vehicles_inactive' => $workspace->veiculos()->where('status', 'I')->count(),
    ],
    passes: fn () => auth()->user()?->is_staff,        // opcional: quem sempre passa (qualquer valor "verdadeiro")
);
```

Em produção a URL precisa ser `https`.

O que vai e volta (contrato completo em `tests/fixtures/access-contract.json`):

- Pedido: `POST {url}/api/v1/access` com `Authorization: Bearer <chave>`. O corpo leva
  `workspace` (`id`, `name`) e `report`. O `report` é o que o callback devolve, mais `enforcing`
  (o pacote preenche: `true` se o modo bloqueia e não há emergência). Campos de uso do contrato:
  `vehicles_active`, `vehicles_inactive`, `tires_last_used_on`, `checklist_last_used_on`,
  `maintenance_last_used_on`, `fines_last_used_on` (data `AAAA-MM-DD` ou `null`).
- Resposta: `{"active": true, "modules": {"tires": true, "checklist": true, "maintenance": false, "fines": false}}`.

## Usar

```php
use Finatto\LicenseClient\AccessMode;
use Finatto\LicenseClient\Facades\FinattoAccess;

FinattoAccess::connect($workspace, $key);       // conecta a chave (consulta na hora; lança AccessException)
FinattoAccess::allows($workspace);              // o ambiente tem acesso?
FinattoAccess::allows($workspace, 'tires');     // e o módulo "tires"?
FinattoAccess::setMode($workspace, AccessMode::BlockModules);
```

`allows` nunca lança e nunca usa a rede: lê só o banco. Sem chave, sem resposta, sem dono (`null`) ou com qualquer erro,
devolve `true`. Passe o model ou o id inteiro já carregado, nunca texto vindo da URL.

### Painel (Livewire)

Redirecione para uma página "Acesso suspenso", que precisa ficar **fora** deste middleware, ou o redirecionamento não
termina. O Livewire ignora outros tipos de resposta.

```php
public function handle(Request $request, Closure $next, ?string $module = null): Response
{
    $workspaceId = (int) session('current_workspace_id');

    if (! FinattoAccess::allows($workspaceId) || ($module !== null && ! FinattoAccess::allows($workspaceId, $module))) {
        return redirect()->route('acesso.suspenso');
    }

    return $next($request);
}
```

### Aplicativo (API)

Responda **423** com o código `ACCESS_SUSPENDED`, só nas leituras. Nunca use 401, 403, 404, 409 ou 422 por causa de
acesso. Login, troca de empresa, `/me`, `/users`, senha e logs ficam sempre abertos.

```php
public function handle(Request $request, Closure $next, ?string $module = null): Response
{
    if ($request->is('api/me', 'api/users')) {   // as outras sempre abertas são envios, e já passam
        return $next($request);
    }

    $workspaceId = app(MobileContext::class)->workspaceId;
    $allowed = FinattoAccess::allows($workspaceId, $module);

    if (! $allowed && $request->isMethodSafe()) {
        return response()->json(['code' => 'ACCESS_SUSPENDED', 'message' => 'Acesso suspenso.'], 423);
    }

    return $next($request);
}
```

## Modos

Os modos valem para qualquer software que use o pacote, não só o SteerSync. Cada ambiente começa em `Observe`. Troque com `FinattoAccess::setMode($workspace, AccessMode::BlockModules)`.

| Modo | O que faz com um "não" |
|---|---|
| `Observe` | só registra no log; deixa passar |
| `BlockSuspended` | bloqueia o ambiente suspenso; "não" de módulo só é registrado |
| `BlockModules` | bloqueia o ambiente suspenso e cada módulo não contratado |

## Cortes retidos

Se mais de 3 ambientes perdem acesso no mesmo dia, as perdas novas ficam **retidas**: ninguém é cortado e o log
avisa (`critical`). Depois de conferir:

```php
$records = FinattoAccess::held();                          // quem está retido; mostre `$record->held` na tela
FinattoAccess::applyHeld($workspace, $record->held);       // aplica o corte, com o que a pessoa viu
```

Guarde `$record->held` ao mostrar a lista e passe de volta no clique. Se a retida mudou nesse meio tempo, o pacote
lança `AccessException` ("confira de novo") e não muda nada.

## Emergência

Libera todos os ambientes de uma vez, sem usar o financeiro:

```php
FinattoAccess::release('Ana', 'Financeiro fora do ar');
FinattoAccess::endRelease('Ana');
```

```sh
php artisan access:release --by=Ana --reason="Financeiro fora do ar"
php artisan access:release --off --by=Ana
```

Sem as opções, o comando pergunta. Sem interação e sem os dados, ele falha dizendo o que passar.

## Quando o financeiro falha

Rede fora do ar, timeout (5 s), redirecionamento, resposta fora do formato ou chave recusada: o pacote **mantém a
resposta anterior**, anota o erro em `last_error` e avisa uma vez no log (`finatto-access`). Ninguém perde acesso por isso.
`connect` com falha lança `AccessException` e não mexe na chave que já estava salva.

## Avisos no log

Todos os avisos saem no log do Laravel, com o prefixo `finatto-access`: erro ao consultar o financeiro (`error`),
perdas retidas (`critical`), lembrete diário de emergência ligada ou retidas pendentes (`warning`) e, no modo Observar,
os acessos que seriam negados (`info`). Não use um canal de log que fale com a rede (Slack, e-mail): ele deixaria as
telas lentas. Acompanhe o arquivo de log com algo que o leia por fora (monitor de logs, alerta sobre `finatto-access`).

## Testes

```sh
composer check     # valida o composer.json, roda o PHPStan (nível max) e o PHPUnit (SQLite)
FINATTO_TEST_DB=mysql vendor/bin/phpunit   # mesma suíte num MySQL descartável em 127.0.0.1:33307
```

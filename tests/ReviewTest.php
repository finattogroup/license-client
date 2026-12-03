<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Tests;

use Finatto\LicenseClient\AccessException;
use Finatto\LicenseClient\Facades\FinattoAccess;
use Finatto\LicenseClient\Models\AccessRecord;
use Finatto\LicenseClient\Models\AccessRelease;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

/**
 * Pontos levantados na revisão do código.
 */
final class ReviewTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function dump(): array
    {
        return [
            'access' => DB::table('finatto_access')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            'releases' => DB::table('finatto_access_releases')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
        ];
    }

    // ------------------------------------------------ 3. applyHeld confere o que a pessoa viu

    #[Test]
    public function apply_held_applies_when_the_person_saw_the_current_held_answer(): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules', ['held' => $this->answer(false)]);

        FinattoAccess::applyHeld($this->workspace, $this->answer(false));

        $row = $this->row();
        $this->assertSame($this->answer(false), $row['answer']);
        $this->assertNull($row['held']);
        $this->assertToday($row['lost_at']);
    }

    #[Test]
    public function the_order_of_modules_does_not_matter_when_conferring_what_was_seen(): void
    {
        $held = ['active' => true, 'modules' => ['tires' => false, 'checklist' => true, 'fines' => false]];
        $seen = ['modules' => ['fines' => false, 'checklist' => true, 'tires' => false], 'active' => true];
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules', ['held' => $held]);

        FinattoAccess::applyHeld($this->workspace, $seen);

        $this->assertSame($held, $this->row()['answer']);
        $this->assertNull($this->row()['held']);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function staleViews(): array
    {
        return [
            'another active' => [['active' => true, 'modules' => ['tires' => false, 'checklist' => true]]],
            'another module value' => [['active' => false, 'modules' => ['tires' => true, 'checklist' => true]]],
            'extra module' => [['active' => false, 'modules' => ['tires' => false, 'checklist' => true, 'fines' => false]]],
            'missing module' => [['active' => false, 'modules' => ['tires' => false]]],
            'empty' => [[]],
        ];
    }

    /**
     * @param  array<string, mixed>  $seen
     */
    #[Test]
    #[DataProvider('staleViews')]
    public function a_held_answer_that_changed_since_it_was_seen_is_refused_and_nothing_changes(array $seen): void
    {
        $held = ['active' => false, 'modules' => ['tires' => false, 'checklist' => true]];
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules', ['held' => $held]);
        $before = $this->dump();

        try {
            FinattoAccess::applyHeld($this->workspace, $seen);
            $this->fail('Devia lançar AccessException.');
        } catch (AccessException $e) {
            $this->assertNotSame('', $e->getMessage());
        }

        $this->assertSame($before, $this->dump());
        $this->assertTrue(FinattoAccess::allows($this->workspace, 'tires'));
    }

    #[Test]
    public function apply_held_with_nothing_held_does_nothing_and_does_not_throw(): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules');
        $before = $this->dump();

        FinattoAccess::applyHeld($this->workspace, $this->answer(false));

        $this->assertSame($before, $this->dump());
    }

    #[Test]
    public function apply_held_for_an_owner_without_a_row_does_nothing(): void
    {
        FinattoAccess::applyHeld(999, $this->answer(false));

        $this->assertSame(0, DB::table('finatto_access')->count());
    }

    // ------------------------------------ 4. connect sobre uma chave antiga que não abre

    #[Test]
    public function connect_replaces_an_old_key_that_no_longer_decrypts(): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules', ['raw_key' => 'cifrada-com-outra-app-key']);
        $this->financeiroReplies(['active' => true, 'modules' => ['tires' => true, 'fines' => true]]);

        FinattoAccess::connect($this->workspace, self::KEY);

        $row = $this->row();
        $this->assertSame(self::KEY, Crypt::decryptString($this->text($row['key'])));
        $this->assertSame(['active' => true, 'modules' => ['tires' => true, 'fines' => true]], $row['answer']);
        $this->assertSame('block_modules', $row['mode']);
        $this->assertNull($row['last_error']);
    }

    // ------------------------------------------------------ 5. dono nulo

    #[Test]
    public function a_null_owner_passes_without_throwing(): void
    {
        $this->addAnsweredRecord(null, $this->answer(false), 'block_modules');

        $nobody = json_decode($this->text('[null]'), true);
        $this->assertIsArray($nobody);
        $access = [$this->app?->make(\Finatto\LicenseClient\FinattoAccess::class), 'allows'];
        $this->assertIsCallable($access);
        $this->assertTrue(call_user_func_array($access, $nobody));
        $this->assertTrue(call_user_func_array($access, array_merge($nobody, ['tires'])));
        $this->assertFalse(FinattoAccess::allows($this->workspace), 'O dono de verdade continua bloqueado.');
    }

    // ------------------------------------ 6. ids de texto parecidos não se misturam

    #[Test]
    public function connect_keeps_look_alike_string_owners_apart(): void
    {
        $a = new Tenant();
        $a->forceFill(['code' => '1e3', 'nome' => 'Exemplo A'])->save();
        $b = new Tenant();
        $b->forceFill(['code' => '1000', 'nome' => 'Exemplo B'])->save();
        $this->configureAccess(owner: Tenant::class);

        $this->financeiroReplies(['active' => true, 'modules' => ['tires' => true]]);
        FinattoAccess::connect($a, 'chave-do-ambiente-a');
        $this->financeiroReplies(['active' => true, 'modules' => ['checklist' => true]]);
        FinattoAccess::connect($b, 'chave-do-ambiente-b');

        $this->assertSame(2, DB::table('finatto_access')->count());
        $rowA = $this->row('1e3');
        $rowB = $this->row('1000');
        $this->assertSame('chave-do-ambiente-a', Crypt::decryptString($this->text($rowA['key'])));
        $this->assertSame('chave-do-ambiente-b', Crypt::decryptString($this->text($rowB['key'])));
        $this->assertSame(['active' => true, 'modules' => ['tires' => true]], $rowA['answer']);
        $this->assertSame(['active' => true, 'modules' => ['checklist' => true]], $rowB['answer']);
    }

    #[Test]
    public function connect_again_on_a_look_alike_owner_updates_only_its_own_row(): void
    {
        $a = new Tenant();
        $a->forceFill(['code' => '1e3', 'nome' => 'Exemplo A'])->save();
        $b = new Tenant();
        $b->forceFill(['code' => '1000', 'nome' => 'Exemplo B'])->save();
        $this->configureAccess(owner: Tenant::class);
        $this->financeiroReplies(['active' => true, 'modules' => ['tires' => true]]);
        FinattoAccess::connect($a, 'chave-do-ambiente-a');
        FinattoAccess::connect($b, 'chave-do-ambiente-b');
        $revisionA = $this->row('1e3')['revision'];

        $this->financeiroReplies(['active' => true, 'modules' => ['tires' => true, 'fines' => true]]);
        FinattoAccess::connect($b, 'chave-nova-do-b-0123');

        $this->assertSame($revisionA, $this->row('1e3')['revision']);
        $this->assertSame('chave-do-ambiente-a', Crypt::decryptString($this->text($this->row('1e3')['key'])));
        $this->assertSame('chave-nova-do-b-0123', Crypt::decryptString($this->text($this->row('1000')['key'])));
    }

    // -------------------------- 7. módulo ausente da resposta nova fica liberado na retida

    #[Test]
    public function a_module_denied_before_and_absent_from_the_new_answer_is_free_after_a_hold(): void
    {
        $old = ['active' => true, 'modules' => ['tires' => true, 'legacy' => false]];
        $new = ['active' => true, 'modules' => ['tires' => false, 'checklist' => true]];
        $workspaces = $this->makeWorkspaces(4);
        foreach ($workspaces as $workspace) {
            $this->addAnsweredRecord($workspace, $old, 'block_modules');
        }
        $this->financeiroRepliesToAll($workspaces, $new);

        FinattoAccess::sync();

        foreach ($workspaces as $workspace) {
            $row = $this->row($workspace);
            $this->assertEquals($new, $row['held'], 'Perda retida, nada cortado.');
            $this->assertEquals(['active' => true, 'modules' => ['tires' => true, 'checklist' => true]], $row['answer']);
            $this->assertTrue(FinattoAccess::allows($workspace, 'legacy'), 'Módulo que a resposta nova não cita passa.');
            $this->assertTrue(FinattoAccess::allows($workspace, 'tires'));
        }
    }

    #[Test]
    public function a_held_answer_without_the_modules_that_were_on_keeps_the_old_answer_valid(): void
    {
        $workspaces = $this->makeWorkspaces(4);
        foreach ($workspaces as $workspace) {
            $this->addAnsweredRecord($workspace, ['active' => true, 'modules' => ['tires' => true, 'fines' => false]], 'block_modules');
        }
        $this->financeiroRepliesToAll($workspaces, ['active' => false, 'modules' => ['fines' => false]]);

        FinattoAccess::sync();

        foreach ($workspaces as $workspace) {
            $this->assertTrue(FinattoAccess::allows($workspace, 'tires'));
            $this->assertFalse(FinattoAccess::allows($workspace, 'fines'), 'A retida não libera o que já era negado.');
        }
    }

    // ------------------------------------------ 8. emergência exige quem e por quê

    /**
     * @return array<string, array{string, string}>
     */
    public static function badReleases(): array
    {
        return [
            'empty by' => ['', 'Financeiro fora do ar'],
            'blank by' => ['   ', 'Financeiro fora do ar'],
            'empty reason' => ['Ana', ''],
            'blank reason' => ['Ana', ' '],
            'line break reason' => ['Ana', "\n"],
        ];
    }

    #[Test]
    #[DataProvider('badReleases')]
    public function release_without_who_or_why_throws_and_writes_nothing(string $by, string $reason): void
    {
        try {
            FinattoAccess::release($by, $reason);
            $this->fail('Devia lançar AccessException.');
        } catch (AccessException) {
            // esperado
        }

        $this->assertSame(0, DB::table('finatto_access_releases')->count());
        $this->assertNull(FinattoAccess::currentRelease());
    }

    #[Test]
    public function end_release_without_who_throws_and_leaves_the_emergency_on(): void
    {
        FinattoAccess::release('Ana', 'Financeiro fora do ar');
        $before = $this->dump();

        foreach (['', '   '] as $by) {
            try {
                FinattoAccess::endRelease($by);
                $this->fail('Devia lançar AccessException.');
            } catch (AccessException) {
                // esperado
            }
        }

        $this->assertSame($before, $this->dump());
        $this->assertNotNull(FinattoAccess::currentRelease());
    }

    // ------------------------------------------------- 9. sem atribuição em massa

    #[Test]
    public function the_record_refuses_mass_assignment(): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules');
        $before = $this->dump();
        $record = AccessRecord::query()->firstOrFail();
        $attributes = ['mode' => 'observe', 'answer' => $this->answer(false), 'held' => $this->answer(false), 'lost_at' => now(), 'revision' => 99, 'owner_id' => 'outro', 'last_error' => 'x'];

        try {
            $record->fill($attributes)->save();
            $record->update($attributes);
        } catch (MassAssignmentException) {
            // recusar com exceção também vale
        }

        $this->assertSame($before, $this->dump());
    }

    #[Test]
    public function the_release_refuses_mass_assignment(): void
    {
        FinattoAccess::release('Ana', 'Financeiro fora do ar');
        $before = $this->dump();
        $release = AccessRelease::query()->firstOrFail();
        $attributes = ['ended_at' => now(), 'ended_by' => 'Intruso', 'started_by' => 'Outro', 'reason' => 'x'];

        try {
            $release->fill($attributes)->save();
            $release->update($attributes);
        } catch (MassAssignmentException) {
            // recusar com exceção também vale
        }

        $this->assertSame($before, $this->dump());
        $this->assertNotNull(FinattoAccess::currentRelease());
    }

    // ------------------- 11. o log da decisão não leva a mensagem da exceção

    #[Test]
    public function the_decision_error_log_has_the_class_and_the_place_but_not_the_message(): void
    {
        $this->addAnsweredRecord(null, $this->answer(false), 'block_modules');
        $this->configureAccess(passes: fn (): bool => throw new RuntimeException('dados pessoais: Fulano de Tal, 000.000.000-00'));

        $this->assertTrue(FinattoAccess::allows($this->workspace));

        $errors = $this->logged('error');
        $this->assertCount(1, $errors);
        $this->assertStringNotContainsString('Fulano', $errors[0]);
        $this->assertStringNotContainsString('000.000.000-00', $errors[0]);
        $this->assertStringNotContainsString('dados pessoais', $errors[0]);
        $this->assertStringContainsString('RuntimeException', $errors[0]);
        $this->assertStringContainsString(basename(__FILE__), $errors[0], 'O local no código ajuda a achar o erro.');
    }

    #[Test]
    public function a_database_error_in_the_decision_does_not_log_the_query(): void
    {
        $this->addAnsweredRecord(null, $this->answer(false), 'block_modules');
        DB::statement('drop table finatto_access');

        $this->assertTrue(FinattoAccess::allows($this->workspace));

        $errors = $this->logged('error');
        $this->assertCount(1, $errors);
        $this->assertStringNotContainsString('SQLSTATE', $errors[0]);
        $this->assertStringNotContainsString('select', strtolower($errors[0]));
        $this->assertStringNotContainsString('owner_id', $errors[0]);
        $this->assertStringContainsString('QueryException', $errors[0]);
    }
}

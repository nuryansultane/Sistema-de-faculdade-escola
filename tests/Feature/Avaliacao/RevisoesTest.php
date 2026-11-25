<?php

namespace Tests\Feature\Avaliacao;

use App\Models\ComponenteAvaliacao;
use App\Models\Docente;
use App\Models\Inscricao;
use App\Models\Leccionacao;
use App\Models\Matricula;
use App\Models\Pauta;
use App\Models\PautaLinha;
use App\Models\RevisaoNota;
use App\Models\User;
use App\Services\InscricaoService;
use App\Services\MatriculaService;
use App\Services\TurmaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Estudantes\Cenario;
use Tests\TestCase;

class RevisoesTest extends TestCase
{
    use Cenario, RefreshDatabase;

    private User $professor;

    private User $director;

    private User $secretaria;

    private Leccionacao $prog1;

    /** @var array<string, Matricula> */
    private array $matriculas = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->montarCurso();
        $ano = $this->anoLectivo('2027');
        foreach (['Ana Macuácua', 'Bento Chissano', 'Carla Mondlane'] as $nome) {
            $matricula = app(MatriculaService::class)->matricular($this->estudante($nome), $this->curso, $ano, 1, 'laboral', $this->admin);
            app(InscricaoService::class)->inscrever($matricula, $ano->periodos[0], $this->ids('prog1', 'mat1'), $this->admin);
            $this->matriculas[explode(' ', $nome)[0]] = $matricula;
        }
        $turmas = app(TurmaService::class);
        $turma = $turmas->criar($ano, $ano->periodos[0], $this->curso, 1, 'A', null, 40);
        $turmas->distribuir($turma);
        $this->professor = $this->utilizadorComPerfil('Docente');
        $this->director = $this->utilizadorComPerfil('Director de curso');
        $this->secretaria = $this->utilizadorComPerfil('Secretaria académica');
        $this->prog1 = Leccionacao::where('turma_id', $turma->id)->where('disciplina_id', $this->disciplinas['prog1']->id)->firstOrFail();
        $turmas->atribuirDocente($this->prog1, Docente::create(['nome' => 'Carlos Mondlane', 'user_id' => $this->professor->id]));

        // Frequência publicada: Ana dispensada (15), Bento admitido (11), Carla excluída (8)
        $this->actingAs($this->professor)->put("/pautas/disciplina/{$this->prog1->id}/plano", ['componentes' => [
            ['nome' => '1.º teste', 'peso' => '50'], ['nome' => '2.º teste', 'peso' => '50'],
        ]]);
        [$t1, $t2] = ComponenteAvaliacao::orderBy('ordem')->pluck('id')->all();
        $this->put("/pautas/disciplina/{$this->prog1->id}/notas", ['notas' => [
            $this->inscricao('Ana')->id => [$t1 => '16', $t2 => '14'],
            $this->inscricao('Bento')->id => [$t1 => '12', $t2 => '10'],
            $this->inscricao('Carla')->id => [$t1 => 'F', $t2 => '16'],
        ]])->assertSessionHasNoErrors();
        $this->submeterEPublicar($this->pauta(Pauta::FREQUENCIA));
    }

    private function inscricao(string $nome): Inscricao
    {
        return Inscricao::where('disciplina_id', $this->disciplinas['prog1']->id)
            ->whereHas('inscricaoPeriodo', fn ($q) => $q->where('matricula_id', $this->matriculas[$nome]->id))->firstOrFail();
    }

    private function pauta(string $epoca): Pauta
    {
        return Pauta::where('leccionacao_id', $this->prog1->id)->where('epoca', $epoca)->firstOrFail();
    }

    private function linha(string $epoca, string $nome): PautaLinha
    {
        return $this->pauta($epoca)->linhas()->where('inscricao_id', $this->inscricao($nome)->id)->firstOrFail();
    }

    private function submeterEPublicar(Pauta $pauta): void
    {
        $this->actingAs($this->professor)->post("/pautas/{$pauta->id}/submeter")->assertSessionHasNoErrors();
        $this->actingAs($this->director)->post("/pautas/{$pauta->id}/validar")->assertSessionHasNoErrors();
        $this->post("/pautas/{$pauta->id}/publicar")->assertSessionHasNoErrors();
    }

    private function exame(string $epoca, string $nome, string $nota): void
    {
        $pauta = $this->pauta($epoca);
        $this->actingAs($this->professor)->put("/pautas/{$pauta->id}/exame", ['notas' => [$this->inscricao($nome)->id => $nota]])->assertSessionHasNoErrors();
        $this->submeterEPublicar($pauta);
    }

    private function pedir(PautaLinha $linha, string $motivo = 'Pede a revisão da prova.'): RevisaoNota
    {
        $this->actingAs($this->secretaria)->post("/pautas/linhas/{$linha->id}/revisao", ['motivo' => $motivo])->assertSessionHasNoErrors();

        return RevisaoNota::latest('id')->firstOrFail();
    }

    public function test_a_revisao_do_exame_guarda_a_nota_anterior_e_aprova_tirando_da_recorrencia(): void
    {
        $this->exame(Pauta::NORMAL, 'Bento', '6'); // 8,5: vai a recorrência
        $this->assertSame(1, $this->pauta(Pauta::RECORRENCIA)->linhas()->count());
        $linha = $this->linha(Pauta::NORMAL, 'Bento');

        // O docente não regista pedidos; a secretaria regista, o director de curso decide
        $this->actingAs($this->professor)->post("/pautas/linhas/{$linha->id}/revisao", ['motivo' => 'x'])->assertForbidden();
        $revisao = $this->pedir($linha, 'A pergunta 3 não foi corrigida.');
        $this->assertSame(RevisaoNota::PEDIDA, $revisao->estado);
        $this->actingAs($this->secretaria)->post("/pautas/linhas/{$linha->id}/revisao", ['motivo' => 'Outra vez'])->assertSessionHasErrors('revisao');
        $this->post("/pautas/revisoes/{$revisao->id}/deferir", ['nota' => '10'])->assertForbidden();

        // Não baixa a nota nem defere a mesma
        $this->actingAs($this->director)->post("/pautas/revisoes/{$revisao->id}/deferir", ['nota' => '5'])->assertSessionHasErrors('nota');
        $this->post("/pautas/revisoes/{$revisao->id}/deferir", ['nota' => '6'])->assertSessionHasErrors('nota');

        // 10 no exame: (11 + 10) / 2 = 10,5, aprova; sai da recorrência, que ainda não fez
        $this->post("/pautas/revisoes/{$revisao->id}/deferir", ['nota' => '10', 'decisao' => 'Pergunta 3 corrigida: +4 valores.'])->assertSessionHasNoErrors();
        $revisao->refresh();
        $this->assertSame(RevisaoNota::DEFERIDA, $revisao->estado);
        $this->assertEquals(6, $revisao->nota_anterior);
        $this->assertEquals(8.5, $revisao->nota_final_anterior);
        $this->assertEquals(10, $revisao->nota_nova);
        $this->assertEquals(10.5, $revisao->nota_final_nova);
        $this->assertSame('aprovado', $linha->fresh()?->situacao);
        $this->assertSame(Inscricao::APROVADO, $this->inscricao('Bento')->estado);
        $this->assertEquals(10.5, $this->inscricao('Bento')->nota_final);
        $this->assertSame(0, $this->pauta(Pauta::RECORRENCIA)->linhas()->count());
        $this->post("/pautas/revisoes/{$revisao->id}/indeferir", ['decisao' => 'x'])->assertSessionHasErrors('revisao');

        $this->get('/pautas/revisoes?estado=deferida')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('avaliacao/revisoes')
            ->has('revisoes.data', 1)
            ->where('revisoes.data.0.estudante', 'Bento Chissano')
            ->where('revisoes.data.0.epoca', 'Exame normal'));
    }

    public function test_a_revisao_da_frequencia_muda_a_situacao_para_cima(): void
    {
        // Carla, excluída com 8, passa a 10: admitida, entra no exame normal (ainda em lançamento)
        $revisao = $this->pedir($this->linha(Pauta::FREQUENCIA, 'Carla'));
        $this->actingAs($this->director)->post("/pautas/revisoes/{$revisao->id}/deferir", ['nota' => '10'])->assertSessionHasNoErrors();
        $this->assertSame('admitido', $this->linha(Pauta::FREQUENCIA, 'Carla')->situacao);
        $this->assertSame(Inscricao::INSCRITO, $this->inscricao('Carla')->estado);
        $this->assertTrue($this->pauta(Pauta::NORMAL)->linhas()->where('inscricao_id', $this->inscricao('Carla')->id)->exists());

        // Ana, dispensada com 15, passa a 16: continua dispensada, com a nota nova
        $revisao = $this->pedir($this->linha(Pauta::FREQUENCIA, 'Ana'));
        $this->actingAs($this->director)->post("/pautas/revisoes/{$revisao->id}/deferir", ['nota' => '16'])->assertSessionHasNoErrors();
        $this->assertEquals(16, $this->inscricao('Ana')->nota_final);

        // Indeferir pede o fundamento
        $revisao = $this->pedir($this->linha(Pauta::FREQUENCIA, 'Ana'), 'Pede mais um valor.');
        $this->actingAs($this->director)->post("/pautas/revisoes/{$revisao->id}/indeferir", ['decisao' => ''])->assertSessionHasErrors('decisao');
        $this->post("/pautas/revisoes/{$revisao->id}/indeferir", ['decisao' => 'A prova está bem corrigida.'])->assertSessionHasNoErrors();
        $this->assertSame(RevisaoNota::INDEFERIDA, $revisao->fresh()?->estado);
        $this->assertEquals(16, $this->inscricao('Ana')->nota_final);
    }

    public function test_quando_nao_se_pede_ou_nao_se_aplica_sozinha(): void
    {
        // O exame normal ainda está em lançamento: corrige-se na pauta
        $normal = $this->pauta(Pauta::NORMAL);
        $this->actingAs($this->secretaria)->post("/pautas/linhas/{$this->linha(Pauta::NORMAL, 'Bento')->id}/revisao", ['motivo' => 'x'])
            ->assertSessionHasErrors('revisao');

        // Bento faz o exame normal (6) e a recorrência (9): a média de frequência já não se revê sozinha
        $this->exame(Pauta::NORMAL, 'Bento', '6');
        $this->exame(Pauta::RECORRENCIA, 'Bento', '9');
        $revisao = $this->pedir($this->linha(Pauta::FREQUENCIA, 'Bento'));
        $this->actingAs($this->director)->post("/pautas/revisoes/{$revisao->id}/deferir", ['nota' => '14'])->assertSessionHasErrors('nota');

        // Rever o exame normal para aprovar, quando já fez a recorrência, também não
        $revisao = $this->pedir($this->linha(Pauta::NORMAL, 'Bento'));
        $this->actingAs($this->director)->post("/pautas/revisoes/{$revisao->id}/deferir", ['nota' => '12'])->assertSessionHasErrors('nota');
        $this->assertSame(RevisaoNota::PEDIDA, $revisao->fresh()?->estado);

        // A pauta fechada já não aceita pedidos
        $this->actingAs($this->secretaria)->post("/pautas/{$normal->id}/fechar")->assertSessionHasNoErrors();
        $this->post("/pautas/linhas/{$this->linha(Pauta::FREQUENCIA, 'Ana')->id}/revisao", ['motivo' => 'x'])->assertSessionHasNoErrors();
        $this->post("/pautas/linhas/{$this->linha(Pauta::NORMAL, 'Bento')->id}/revisao", ['motivo' => 'x'])->assertSessionHasErrors('revisao');

        // Na disciplina, a secretaria vê as notas que pode mandar rever e os pedidos
        $this->get("/pautas/disciplina/{$this->prog1->id}")->assertInertia(fn (Assert $page) => $page
            ->has('revisoes', 3)
            ->where('podeRever', false)
            ->where('linhasRevisiveis', fn ($l) => collect($l)->every(fn ($o) => ! str_contains($o['rotulo'], 'Exame normal'))));
    }
}

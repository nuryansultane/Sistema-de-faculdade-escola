<?php

namespace Tests\Feature\Avaliacao;

use App\Models\ComponenteAvaliacao;
use App\Models\Docente;
use App\Models\Inscricao;
use App\Models\Leccionacao;
use App\Models\Matricula;
use App\Models\Pauta;
use App\Models\User;
use App\Services\InscricaoService;
use App\Services\MatriculaService;
use App\Services\TurmaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Estudantes\Cenario;
use Tests\TestCase;

class EpocaEspecialTest extends TestCase
{
    use Cenario, RefreshDatabase;

    private User $professor;

    private User $director;

    private Leccionacao $prog1;

    /** @var array<string, Matricula> */
    private array $matriculas = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->montarCurso();
        $ano = $this->anoLectivo('2027');
        foreach (['Ana Macuácua', 'Bento Chissano'] as $nome) {
            $matricula = app(MatriculaService::class)->matricular($this->estudante($nome), $this->curso, $ano, 1, 'laboral', $this->admin);
            app(InscricaoService::class)->inscrever($matricula, $ano->periodos[0], $this->ids('prog1', 'mat1'), $this->admin);
            $this->matriculas[explode(' ', $nome)[0]] = $matricula;
        }
        $turmas = app(TurmaService::class);
        $turma = $turmas->criar($ano, $ano->periodos[0], $this->curso, 1, 'A', null, 40);
        $turmas->distribuir($turma);
        $this->professor = $this->utilizadorComPerfil('Docente');
        $this->director = $this->utilizadorComPerfil('Director de curso');
        $this->prog1 = Leccionacao::where('turma_id', $turma->id)->where('disciplina_id', $this->disciplinas['prog1']->id)->firstOrFail();
        $turmas->atribuirDocente($this->prog1, Docente::create(['nome' => 'Carlos Mondlane', 'user_id' => $this->professor->id]));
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

    /** O docente submete; o director de curso valida e publica. */
    private function submeterEPublicar(Pauta $pauta): void
    {
        $this->actingAs($this->professor)->post("/pautas/{$pauta->id}/submeter")->assertSessionHasNoErrors();
        $this->actingAs($this->director)->post("/pautas/{$pauta->id}/validar")->assertSessionHasNoErrors();
        $this->post("/pautas/{$pauta->id}/publicar")->assertSessionHasNoErrors();
    }

    /** Ana dispensa (15); Bento vai a exame (11), tira 6 no normal e 4 na recorrência: reprova com 7,5. */
    private function bentoReprovado(): Inscricao
    {
        $this->actingAs($this->professor)->put("/pautas/disciplina/{$this->prog1->id}/plano", ['componentes' => [
            ['nome' => '1.º teste', 'peso' => '50'], ['nome' => '2.º teste', 'peso' => '50'],
        ]])->assertSessionHasNoErrors();
        [$t1, $t2] = ComponenteAvaliacao::orderBy('ordem')->pluck('id')->all();
        $ana = $this->inscricao('Ana');
        $bento = $this->inscricao('Bento');
        $this->put("/pautas/disciplina/{$this->prog1->id}/notas", ['notas' => [
            $ana->id => [$t1 => '16', $t2 => '14'],
            $bento->id => [$t1 => '12', $t2 => '10'],
        ]])->assertSessionHasNoErrors();
        $this->submeterEPublicar($this->pauta(Pauta::FREQUENCIA));

        foreach ([Pauta::NORMAL => '6', Pauta::RECORRENCIA => '4'] as $epoca => $nota) {
            $pauta = $this->pauta($epoca);
            $this->actingAs($this->professor)->put("/pautas/{$pauta->id}/exame", ['notas' => [$bento->id => $nota]])->assertSessionHasNoErrors();
            $this->submeterEPublicar($pauta);
        }
        $this->assertSame('reprovado', $bento->fresh()?->estado);

        return $bento;
    }

    public function test_quem_reprovou_vai_a_epoca_especial_com_o_motivo_e_a_aprovacao_conta(): void
    {
        $bento = $this->bentoReprovado();
        $ana = $this->inscricao('Ana');

        // O director de curso vê quem pode ir à época especial: só o Bento, a quem faltam as 5 disciplinas do plano
        $this->actingAs($this->director)->get("/pautas/disciplina/{$this->prog1->id}")->assertInertia(fn (Assert $page) => $page
            ->has('candidatosEspecial', 1)
            ->where('candidatosEspecial.0.nome', 'Bento Chissano')
            ->where('candidatosEspecial.0.em_falta', 5)
            ->where('pautas.especial', null));

        $rota = "/pautas/disciplina/{$this->prog1->id}/especial";
        $this->post($rota, ['inscricao_id' => $bento->id, 'motivo' => ''])->assertSessionHasErrors('motivo');
        $this->post($rota, ['inscricao_id' => $ana->id, 'motivo' => 'Finalista'])->assertSessionHasErrors('especial');
        $this->actingAs($this->professor)->post($rota, ['inscricao_id' => $bento->id, 'motivo' => 'Trabalhador-estudante'])->assertForbidden();
        $this->actingAs($this->director)->post($rota, ['inscricao_id' => $bento->id, 'motivo' => 'Trabalhador-estudante'])->assertSessionHasNoErrors();
        $this->post($rota, ['inscricao_id' => $bento->id, 'motivo' => 'Outra vez'])->assertSessionHasErrors('especial');

        $especial = $this->pauta(Pauta::ESPECIAL);
        $this->assertSame(Pauta::RASCUNHO, $especial->estado);
        $this->assertSame('Trabalhador-estudante', $especial->linhas()->value('observacao'));

        // 16 no exame especial: (11 + 16) / 2 = 13,5, aprova
        $this->actingAs($this->professor)->put("/pautas/{$especial->id}/exame", ['notas' => [$bento->id => '16']])->assertSessionHasNoErrors();
        $this->submeterEPublicar($especial);
        $this->assertSame(Inscricao::APROVADO, $bento->fresh()?->estado);
        $this->assertEquals(13.5, $bento->fresh()?->nota_final);

        $this->actingAs($this->director)->get("/pautas/disciplina/{$this->prog1->id}")->assertInertia(fn (Assert $page) => $page
            ->has('candidatosEspecial', 0)
            ->where('pautas.especial.estado', Pauta::PUBLICADA)
            ->where("pautas.especial.linhas.{$bento->id}.observacao", 'Trabalhador-estudante'));
    }

    public function test_a_secretaria_fecha_a_pauta_e_a_epoca(): void
    {
        $this->bentoReprovado();
        $normal = $this->pauta(Pauta::NORMAL);
        $secretaria = $this->utilizadorComPerfil('Secretaria académica');

        // Só quem fecha a época o faz, e só pautas publicadas
        $this->actingAs($this->director)->post("/pautas/{$normal->id}/fechar")->assertForbidden();
        $this->actingAs($secretaria)->post("/pautas/{$normal->id}/fechar")->assertSessionHasNoErrors();
        $this->assertSame(Pauta::FECHADA, $normal->fresh()?->estado);
        $this->assertNotNull($normal->fresh()?->fechada_em);
        $this->post("/pautas/{$normal->id}/fechar")->assertSessionHasErrors('pauta');

        // Fechar a época: as outras publicadas do 1.º semestre (frequência e recorrência)
        $periodo = $this->prog1->turma->ano_lectivo_id.':'.$this->prog1->turma->periodo_id;
        $this->get('/pautas')->assertInertia(fn (Assert $page) => $page
            ->has('periodosParaFechar', 1)
            ->where('periodosParaFechar.0.valor', $periodo));
        $this->post('/pautas/fechar', ['periodo' => $periodo])->assertSessionHasNoErrors()->assertSessionHas('sucesso', '2 pautas fechadas.');
        $this->assertSame(3, Pauta::where('estado', Pauta::FECHADA)->count());
        $this->get('/pautas')->assertInertia(fn (Assert $page) => $page->has('periodosParaFechar', 0));

        // Fechada, a pauta continua a contar e a imprimir-se como definitiva
        $this->get("/pautas/{$normal->id}/imprimir")->assertOk()->assertInertia(fn (Assert $page) => $page->where('pauta.estado', Pauta::FECHADA));
    }
}

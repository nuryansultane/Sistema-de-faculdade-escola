<?php

namespace App\Http\Controllers\Avaliacao;

use App\Http\Controllers\Controller;
use App\Models\Pauta;
use App\Models\PautaLinha;
use App\Models\RevisaoNota;
use App\Models\User;
use App\Services\RevisaoService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Pedidos de revisão de nota: a secretaria regista o pedido do estudante; o director de curso decide. */
class RevisaoController extends Controller
{
    public function __construct(private readonly RevisaoService $servico) {}

    public function index(Request $request): Response
    {
        $estado = (string) $request->query('estado', RevisaoNota::PEDIDA);

        $revisoes = RevisaoNota::query()
            ->with(['linha.pauta.leccionacao.disciplina', 'linha.pauta.leccionacao.turma', 'linha.inscricao.estudante', 'pedidaPor', 'decididaPor'])
            ->when(array_key_exists($estado, RevisaoNota::ESTADOS), fn (Builder $q) => $q->where('estado', $estado))
            ->latest('id')
            ->paginate(25)->withQueryString()
            ->through(fn (RevisaoNota $r) => self::linha($r));

        return Inertia::render('avaliacao/revisoes', [
            'revisoes' => $revisoes,
            'filtros' => ['estado' => $estado],
            'estados' => collect(RevisaoNota::ESTADOS)->map(fn (string $r, string $v) => ['valor' => $v, 'rotulo' => $r])->values(),
        ]);
    }

    public function store(Request $request, PautaLinha $linha): RedirectResponse
    {
        $v = $request->validate(['motivo' => ['required', 'string', 'max:1000']], ['motivo.required' => 'Escreva o que o estudante pede e porquê.']);
        $this->servico->pedir($linha, (string) $v['motivo'], $this->utilizador($request));

        return back()->with('sucesso', 'Pedido de revisão registado: segue para o director de curso.');
    }

    public function deferir(Request $request, RevisaoNota $revisao): RedirectResponse
    {
        $v = $request->validate([
            'nota' => ['required', 'string', 'max:10'],
            'decisao' => ['nullable', 'string', 'max:1000'],
        ], ['nota.required' => 'Escreva a nova nota.']);
        $this->servico->deferir($revisao, (string) $v['nota'], (string) ($v['decisao'] ?? ''), $this->utilizador($request));

        return back()->with('sucesso', 'Revisão deferida: a pauta e o resultado do estudante foram actualizados.');
    }

    public function indeferir(Request $request, RevisaoNota $revisao): RedirectResponse
    {
        $v = $request->validate(['decisao' => ['required', 'string', 'max:1000']], ['decisao.required' => 'Escreva o fundamento do indeferimento.']);
        $this->servico->indeferir($revisao, (string) $v['decisao'], $this->utilizador($request));

        return back()->with('sucesso', 'Revisão indeferida.');
    }

    /** @return array<string, mixed> */
    public static function linha(RevisaoNota $r): array
    {
        $pauta = $r->linha->pauta;

        return [
            'id' => $r->id,
            'estado' => $r->estado,
            'estado_rotulo' => RevisaoNota::ESTADOS[$r->estado] ?? $r->estado,
            'estudante' => $r->linha->inscricao->estudante->nome,
            'numero' => $r->linha->inscricao->estudante->numero,
            'leccionacao_id' => $pauta->leccionacao_id,
            'disciplina' => $pauta->leccionacao->disciplina->nome,
            'turma' => $pauta->leccionacao->turma->designacao(),
            'epoca' => Pauta::EPOCAS[$pauta->epoca] ?? $pauta->epoca,
            'motivo' => $r->motivo,
            'nota_anterior' => $r->nota_anterior,
            'nota_final_anterior' => $r->nota_final_anterior,
            'nota_nova' => $r->nota_nova,
            'nota_final_nova' => $r->nota_final_nova,
            'decisao' => $r->decisao,
            'pedida_em' => $r->created_at->toIso8601String(),
            'pedida_por' => $r->pedidaPor?->name,
            'decidida_por' => $r->decididaPor?->name,
            'decidida_em' => $r->decidida_em?->toIso8601String(),
        ];
    }

    private function utilizador(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}

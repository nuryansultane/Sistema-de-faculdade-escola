<?php

namespace App\Services;

use App\Models\Inscricao;
use App\Models\Pauta;
use App\Models\PautaLinha;
use App\Models\RevisaoNota;
use App\Models\User;
use App\Support\Escala;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Revisões de nota (RF-75, RN-09). A pauta publicada não se altera: a revisão guarda a nota anterior e a nova, o
 * motivo do pedido, a decisão e quem decidiu, e só então a linha da pauta e a inscrição passam a ter a nota revista.
 *
 * Regras: pede-se enquanto a pauta está publicada (fechada, já não); não há revisão de uma prova a que o estudante
 * faltou; a revisão não baixa a nota. Se a nova nota muda o resultado, as pautas seguintes acertam-se: quem passa a
 * aprovar no exame normal sai da recorrência (enquanto não fez a prova), o excluído que passa a admitido entra no exame
 * normal, e assim por diante. Se o estudante já fez a prova seguinte, a revisão não se aplica sozinha: diz porquê.
 */
class RevisaoService
{
    public function pedir(PautaLinha $linha, string $motivo, User $autor): RevisaoNota
    {
        $linha->loadMissing(['pauta', 'inscricao.estudante']);
        $pauta = $linha->pauta;
        if ($pauta->estado === Pauta::FECHADA) {
            throw ValidationException::withMessages(['revisao' => 'A pauta está fechada: já não se pedem revisões.']);
        }
        if ($pauta->estado !== Pauta::PUBLICADA) {
            throw ValidationException::withMessages(['revisao' => 'Só se pede revisão de uma pauta publicada; antes disso, corrige-se na própria pauta.']);
        }
        if ($linha->faltou || $linha->nota === null) {
            throw ValidationException::withMessages(['revisao' => 'O estudante faltou: não há prova para rever.']);
        }
        if ($linha->revisoes()->where('estado', RevisaoNota::PEDIDA)->exists()) {
            throw ValidationException::withMessages(['revisao' => 'Já há um pedido de revisão desta nota por decidir.']);
        }

        $revisao = $linha->revisoes()->create([
            'estado' => RevisaoNota::PEDIDA,
            'motivo' => trim($motivo),
            'pedida_por' => $autor->id,
            'nota_anterior' => $linha->nota,
            'nota_final_anterior' => $linha->nota_final,
        ]);
        $this->registar($pauta, "Revisão pedida: {$linha->inscricao->estudante->nome} ({$linha->inscricao->estudante->numero}), "
            .mb_strtolower(Pauta::EPOCAS[$pauta->epoca]).', nota '.$this->texto($linha->nota), ['motivo' => $motivo]);

        return $revisao;
    }

    /** Defere com a nova nota: a pauta e a inscrição passam a tê-la, e as épocas seguintes acertam-se. */
    public function deferir(RevisaoNota $revisao, string $notaTexto, string $decisao, User $autor): void
    {
        $this->exigirPorDecidir($revisao);
        $revisao->loadMissing(['linha.pauta', 'linha.inscricao.estudante']);
        $linha = $revisao->linha;
        $pauta = $linha->pauta;
        if ($pauta->estado !== Pauta::PUBLICADA) {
            throw ValidationException::withMessages(['revisao' => 'A pauta já não está publicada (foi fechada): a revisão não se aplica.']);
        }
        $nova = Escala::lerNumero($notaTexto);
        if ($nova === null || ! Escala::valida($nova)) {
            throw ValidationException::withMessages(['nota' => 'Escreva a nova nota, de 0 a '.Escala::maxima().'.']);
        }
        $nova = Escala::arredondar($nova);
        if (bccomp($nova, (string) $linha->nota, 2) < 0) {
            throw ValidationException::withMessages(['nota' => 'A revisão não baixa a nota (era '.$this->texto($linha->nota).').']);
        }
        if (bccomp($nova, (string) $linha->nota, 2) === 0) {
            throw ValidationException::withMessages(['nota' => 'É a mesma nota: indefira o pedido.']);
        }

        DB::transaction(function () use ($revisao, $linha, $pauta, $nova, $decisao, $autor) {
            if ($pauta->epoca === Pauta::FREQUENCIA) {
                $this->reverFrequencia($linha, $nova);
            } else {
                $this->reverExame($linha, $nova);
            }
            $linha->refresh();
            $revisao->update([
                'estado' => RevisaoNota::DEFERIDA,
                'nota_nova' => $nova,
                'nota_final_nova' => $linha->nota_final,
                'decisao' => trim($decisao) !== '' ? trim($decisao) : null,
                'decidida_por' => $autor->id,
                'decidida_em' => now(),
            ]);
            $this->registar($pauta, "Revisão deferida: {$linha->inscricao->estudante->nome}, "
                .mb_strtolower(Pauta::EPOCAS[$pauta->epoca]).' de '.$this->texto((string) $revisao->nota_anterior).' para '.$this->texto($nova),
                ['decisao' => $decisao]);
        });
    }

    public function indeferir(RevisaoNota $revisao, string $decisao, User $autor): void
    {
        $this->exigirPorDecidir($revisao);
        $revisao->loadMissing(['linha.pauta', 'linha.inscricao.estudante']);
        $revisao->update(['estado' => RevisaoNota::INDEFERIDA, 'decisao' => trim($decisao), 'decidida_por' => $autor->id, 'decidida_em' => now()]);
        $this->registar($revisao->linha->pauta, "Revisão indeferida: {$revisao->linha->inscricao->estudante->nome}", ['decisao' => $decisao]);
    }

    /** Média de frequência revista: a situação pode mudar (excluído → admitido → dispensado). */
    private function reverFrequencia(PautaLinha $linha, string $media): void
    {
        $antes = (string) $linha->situacao;
        $depois = Escala::situacaoFrequencia($media);
        $inscricao = $linha->inscricao;
        $normal = $this->pautaDaEpoca($linha, Pauta::NORMAL);
        if ($antes === 'admitido' && $this->jaFezExame($linha)) {
            throw ValidationException::withMessages(['nota' => 'O estudante já fez exame com esta média: peça antes a revisão da nota do exame.']);
        }

        if ($antes !== $depois) {
            if ($antes === 'admitido') {
                // Deixa de ir a exame: sai do exame normal, se ainda não o fez
                $this->sairDaPauta($normal, $inscricao, 'exame normal');
            }
            if ($depois === 'admitido') {
                // Passa a ir a exame: entra no exame normal, se ainda está em lançamento
                if ($normal !== null && ! $normal->editavel()) {
                    throw ValidationException::withMessages(['nota' => 'A pauta do exame normal já foi submetida: devolvam-na ao docente para acrescentar o estudante.']);
                }
                $normal ??= Pauta::create(['leccionacao_id' => $linha->pauta->leccionacao_id, 'epoca' => Pauta::NORMAL, 'estado' => Pauta::RASCUNHO]);
                $normal->linhas()->firstOrCreate(['inscricao_id' => $inscricao->id]);
            }
        }

        $linha->update(['nota' => $media, 'nota_final' => $depois === 'admitido' ? null : $media, 'situacao' => $depois]);
        $inscricao->update(match ($depois) {
            'dispensado' => ['estado' => Inscricao::APROVADO, 'nota_final' => $media],
            'admitido' => ['estado' => Inscricao::INSCRITO, 'nota_final' => null],
            default => ['estado' => 'excluido', 'nota_final' => $media],
        });
    }

    /** Tem alguma prova de exame feita (nota ou falta) nesta disciplina, ou o exame normal já foi submetido? */
    private function jaFezExame(PautaLinha $linha): bool
    {
        return PautaLinha::where('inscricao_id', $linha->inscricao_id)
            ->whereHas('pauta', fn ($q) => $q->where('leccionacao_id', $linha->pauta->leccionacao_id)->where('epoca', '!=', Pauta::FREQUENCIA))
            ->where(fn ($q) => $q->whereNotNull('nota')->orWhere('faltou', true)->orWhereHas('pauta', fn ($p) => $p->where('estado', '!=', Pauta::RASCUNHO)))
            ->exists();
    }

    /** Nota de exame revista: a nota final recalcula-se com a média de frequência; aprovar tira-o das épocas seguintes. */
    private function reverExame(PautaLinha $linha, string $exame): void
    {
        $pauta = $linha->pauta;
        $inscricao = $linha->inscricao;
        $media = PautaLinha::whereHas('pauta', fn ($q) => $q->where('leccionacao_id', $pauta->leccionacao_id)->where('epoca', Pauta::FREQUENCIA))
            ->where('inscricao_id', $inscricao->id)->value('nota');
        $final = Escala::notaFinal((string) ($media ?? $exame), $exame);
        $aprovado = Escala::aprovado($final);

        if ($aprovado && $linha->situacao !== 'aprovado') {
            $seguinte = match ($pauta->epoca) {
                Pauta::NORMAL => [Pauta::RECORRENCIA, 'exame de recorrência'],
                Pauta::RECORRENCIA => [Pauta::ESPECIAL, 'época especial'],
                default => null,
            };
            if ($seguinte !== null) {
                $this->sairDaPauta($this->pautaDaEpoca($linha, $seguinte[0]), $inscricao, $seguinte[1]);
            }
        }

        $linha->update(['nota' => $exame, 'nota_final' => $final, 'situacao' => $aprovado ? 'aprovado' : 'reprovado']);
        if ($aprovado) {
            $inscricao->update(['estado' => Inscricao::APROVADO, 'nota_final' => $final]);
        } elseif ($pauta->epoca !== Pauta::NORMAL) {
            // Continua reprovado, com a nota final revista
            $inscricao->update(['nota_final' => $final]);
        }
    }

    /** Tira o estudante da pauta da época seguinte, se ainda não fez essa prova; se já a fez, a revisão não se aplica. */
    private function sairDaPauta(?Pauta $pauta, Inscricao $inscricao, string $nome): void
    {
        if ($pauta === null) {
            return;
        }
        $linha = $pauta->linhas()->where('inscricao_id', $inscricao->id)->first();
        if ($linha === null) {
            return;
        }
        if (! $pauta->editavel() || $linha->nota !== null || $linha->faltou) {
            throw ValidationException::withMessages(['nota' => "O estudante já fez o {$nome} (ou a pauta já foi submetida): reveja antes essa nota."]);
        }
        $linha->delete();
    }

    private function pautaDaEpoca(PautaLinha $linha, string $epoca): ?Pauta
    {
        return Pauta::where('leccionacao_id', $linha->pauta->leccionacao_id)->where('epoca', $epoca)->first();
    }

    private function exigirPorDecidir(RevisaoNota $revisao): void
    {
        if ($revisao->estado !== RevisaoNota::PEDIDA) {
            throw ValidationException::withMessages(['revisao' => 'Este pedido já foi decidido ('.mb_strtolower(RevisaoNota::ESTADOS[$revisao->estado]).').']);
        }
    }

    /** 12.50 → "12,5" */
    private function texto(?string $nota): string
    {
        if ($nota === null) {
            return '—';
        }

        return str_replace('.', ',', str_contains($nota, '.') ? rtrim(rtrim($nota, '0'), '.') : $nota);
    }

    /** @param array<string, mixed> $propriedades */
    private function registar(Pauta $pauta, string $descricao, array $propriedades = []): void
    {
        activity('pautas')->performedOn($pauta)->withProperties($propriedades)->log($descricao);
    }
}

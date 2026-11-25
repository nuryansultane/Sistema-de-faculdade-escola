/**
 * Pedidos de revisão de nota (RN-09): a lista com o pedido, a nota anterior e a revista, e, para quem decide
 * (pautas.rever), deferir com a nova nota ou indeferir com o fundamento. Usado na disciplina e na lista de revisões.
 */
import { Estado, type CorEstado } from '@/components/erp';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { formatData } from '@/lib/format';
import { type SharedData } from '@/types';
import { Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';

export interface Revisao {
    id: number;
    estado: 'pedida' | 'deferida' | 'indeferida';
    estado_rotulo: string;
    estudante: string;
    numero: string;
    leccionacao_id: number;
    disciplina: string;
    turma: string;
    epoca: string;
    motivo: string;
    nota_anterior: string | null;
    nota_final_anterior: string | null;
    nota_nova: string | null;
    nota_final_nova: string | null;
    decisao: string | null;
    pedida_em: string;
    pedida_por: string | null;
    decidida_por: string | null;
    decidida_em: string | null;
}

const COR: Record<Revisao['estado'], CorEstado> = { pedida: 'laranja', deferida: 'verde', indeferida: 'cinza' };

export const notaTexto = (n: string | null) => (n === null ? '—' : String(Number(n)).replace('.', ','));

function Decidir({ revisao }: { revisao: Revisao }) {
    const [nota, setNota] = useState('');
    const [decisao, setDecisao] = useState('');
    const { errors } = usePage<SharedData & { errors: Record<string, string> }>().props;
    const opcoes = { preserveScroll: true };
    return (
        <div className="flex flex-col gap-1.5">
            <div className="flex flex-wrap gap-1.5">
                <Input
                    value={nota}
                    onChange={(e) => setNota(e.target.value)}
                    inputMode="decimal"
                    placeholder="Nova nota"
                    aria-label={`Nova nota de ${revisao.estudante}`}
                    className="w-28 tabular-nums"
                />
                <Input
                    value={decisao}
                    onChange={(e) => setDecisao(e.target.value)}
                    placeholder="Fundamento da decisão"
                    aria-label={`Fundamento da decisão sobre ${revisao.estudante}`}
                    className="min-w-56 flex-1"
                />
            </div>
            <div className="flex justify-end gap-1.5">
                <Button
                    size="sm"
                    variant="outline"
                    disabled={decisao.trim() === ''}
                    onClick={() => router.post(route('revisoes.indeferir', revisao.id), { decisao }, opcoes)}
                >
                    Indeferir
                </Button>
                <Button
                    size="sm"
                    disabled={nota.trim() === ''}
                    onClick={() => router.post(route('revisoes.deferir', revisao.id), { nota, decisao }, opcoes)}
                >
                    Deferir com esta nota
                </Button>
            </div>
            <InputError message={errors.nota ?? errors.decisao ?? errors.revisao} />
        </div>
    );
}

export function ListaRevisoes({
    revisoes,
    podeRever,
    mostrarDisciplina = false,
}: {
    revisoes: Revisao[];
    podeRever: boolean;
    mostrarDisciplina?: boolean;
}) {
    return (
        <ul className="divide-y">
            {revisoes.map((r) => (
                <li key={r.id} className="grid gap-3 px-4 py-3 text-[13.5px] md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
                    <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                            <span className="font-medium">{r.estudante}</span>
                            <span className="text-muted-foreground font-mono text-[11.5px]">{r.numero}</span>
                            <Estado cor={COR[r.estado]}>{r.estado_rotulo}</Estado>
                        </div>
                        <div className="text-muted-foreground text-[12.5px]">
                            {mostrarDisciplina && (
                                <>
                                    <Link href={route('avaliacao.show', r.leccionacao_id)} className="hover:underline">
                                        {r.disciplina} · {r.turma}
                                    </Link>{' '}
                                    ·{' '}
                                </>
                            )}
                            {r.epoca} · pedida a {formatData(r.pedida_em)}
                            {r.pedida_por && ` por ${r.pedida_por}`}
                        </div>
                        <p className="mt-1">{r.motivo}</p>
                    </div>
                    <div className="min-w-0">
                        <div className="tabular-nums">
                            Nota {notaTexto(r.nota_anterior)}
                            {r.nota_final_anterior !== null &&
                                r.nota_final_anterior !== r.nota_anterior &&
                                ` (final ${notaTexto(r.nota_final_anterior)})`}
                            {r.estado === 'deferida' && (
                                <>
                                    {' '}
                                    → <b>{notaTexto(r.nota_nova)}</b>
                                    {r.nota_final_nova !== null && r.nota_final_nova !== r.nota_nova && ` (final ${notaTexto(r.nota_final_nova)})`}
                                </>
                            )}
                        </div>
                        {r.decisao && (
                            <p className="text-muted-foreground mt-0.5 text-[12.5px]">
                                {r.decidida_por ? `${r.decidida_por}: ` : ''}
                                {r.decisao}
                            </p>
                        )}
                        {r.estado === 'pedida' && podeRever && (
                            <div className="mt-2">
                                <Decidir revisao={r} />
                            </div>
                        )}
                    </div>
                </li>
            ))}
        </ul>
    );
}

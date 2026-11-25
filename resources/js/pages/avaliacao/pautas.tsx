import { Bloco, Estado, LinhaVazia, Paginacao, TituloPagina, type CorEstado, type Pagina } from '@/components/erp';
import { Button } from '@/components/ui/button';
import { CaixaEscolha } from '@/components/ui/caixa-escolha';
import { useFiltros } from '@/hooks/use-filtros';
import AppLayout from '@/layouts/app-layout';
import { formatRelativo } from '@/lib/format';
import { type Opcao } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { Lock } from 'lucide-react';
import { useState } from 'react';

interface Linha {
    id: number;
    codigo: string | null;
    leccionacao_id: number;
    disciplina: string;
    turma: string;
    curso: string;
    periodo: string;
    docente: string | null;
    epoca: string;
    estado: 'rascunho' | 'submetida' | 'validada' | 'publicada' | 'fechada';
    estado_rotulo: string;
    estudantes: number;
    actualizada: string;
}

interface Props {
    pautas: Pagina<Linha>;
    filtros: { estado: string; epoca: string };
    estados: Opcao[];
    epocas: Opcao[];
    periodosParaFechar: Opcao[];
}

const COR: Record<Linha['estado'], CorEstado> = { rascunho: 'laranja', submetida: 'azul', validada: 'azul', publicada: 'verde', fechada: 'cinza' };

/** Fecha a época: as pautas publicadas do período escolhido; depois disso não se pedem revisões. */
function FecharEpoca({ periodos }: { periodos: Opcao[] }) {
    const [periodo, setPeriodo] = useState(periodos[0]?.valor ?? '');
    const fechar = () => {
        const rotulo = periodos.find((p) => p.valor === periodo)?.rotulo ?? '';
        if (confirm(`Fechar as pautas publicadas de ${rotulo}? Depois de fechadas, já não se pedem revisões de nota.`)) {
            router.post(route('pautas.fechar-periodo'), { periodo }, { preserveScroll: true });
        }
    };
    return (
        <div className="painel mb-4 flex flex-col gap-2 px-4 py-3 sm:flex-row sm:items-center">
            <div className="flex-1 text-[13.5px]">
                <span className="font-medium">Fechar a época</span>
                <span className="text-muted-foreground"> · as pautas publicadas ficam fechadas e já não se pedem revisões.</span>
            </div>
            <CaixaEscolha value={periodo} onChange={(e) => setPeriodo(e.target.value)} className="sm:max-w-72" aria-label="Período a fechar">
                {periodos.map((p) => (
                    <option key={p.valor} value={p.valor}>
                        {p.rotulo}
                    </option>
                ))}
            </CaixaEscolha>
            <Button size="sm" variant="outline" onClick={fechar} disabled={periodo === ''}>
                <Lock /> Fechar
            </Button>
        </div>
    );
}

export default function Pautas({ pautas, filtros: iniciais, estados, epocas, periodosParaFechar }: Props) {
    const { filtros, mudar } = useFiltros(route('pautas.index'), iniciais);

    return (
        <AppLayout>
            <Head title="Pautas" />
            <TituloPagina
                titulo="Pautas"
                contagem={pautas.total}
                descricao="O docente lança e submete; o director de curso valida e publica. Só as pautas publicadas contam para os estudantes."
                accoes={
                    <Button asChild size="sm" variant="outline">
                        <Link href={route('revisoes.index')}>Revisões de nota</Link>
                    </Button>
                }
            />
            {periodosParaFechar.length > 0 && <FecharEpoca periodos={periodosParaFechar} />}
            <div className="mb-3 flex flex-col gap-2 sm:flex-row">
                <CaixaEscolha value={filtros.estado} onChange={(e) => mudar('estado', e.target.value)} className="sm:max-w-52" aria-label="Estado">
                    <option value="">Todos os estados</option>
                    {estados.map((e) => (
                        <option key={e.valor} value={e.valor}>
                            {e.rotulo}
                        </option>
                    ))}
                </CaixaEscolha>
                <CaixaEscolha value={filtros.epoca} onChange={(e) => mudar('epoca', e.target.value)} className="sm:max-w-52" aria-label="Época">
                    <option value="">Todas as épocas</option>
                    {epocas.map((e) => (
                        <option key={e.valor} value={e.valor}>
                            {e.rotulo}
                        </option>
                    ))}
                </CaixaEscolha>
            </div>
            <Bloco>
                <table className="tabela">
                    <thead>
                        <tr>
                            <th>Disciplina</th>
                            <th>Turma</th>
                            <th>Época</th>
                            <th>Docente</th>
                            <th className="text-right">Estudantes</th>
                            <th>Estado</th>
                        </tr>
                    </thead>
                    <tbody>
                        {pautas.data.length === 0 && <LinhaVazia colunas={6} texto="Nenhuma pauta com estes filtros." />}
                        {pautas.data.map((p) => (
                            <tr key={p.id}>
                                <td>
                                    <Link href={route('avaliacao.show', p.leccionacao_id)} className="font-medium hover:underline">
                                        {p.disciplina}
                                    </Link>
                                    <div className="text-muted-foreground text-[12px]">{p.periodo}</div>
                                </td>
                                <td>
                                    {p.turma}
                                    <div className="text-muted-foreground text-[12px]">{p.curso}</div>
                                </td>
                                <td>{p.epoca}</td>
                                <td>{p.docente ?? '—'}</td>
                                <td className="text-right tabular-nums">{p.estudantes}</td>
                                <td>
                                    <Estado cor={COR[p.estado]}>{p.estado_rotulo}</Estado>
                                    <div className="text-muted-foreground text-[12px]">
                                        {p.codigo ? `${p.codigo} · ` : ''}
                                        {formatRelativo(p.actualizada)}
                                    </div>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
                <Paginacao pagina={pautas} />
            </Bloco>
        </AppLayout>
    );
}

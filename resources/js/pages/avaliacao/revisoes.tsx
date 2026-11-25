import { Bloco, Paginacao, TituloPagina, type Pagina } from '@/components/erp';
import { ListaRevisoes, type Revisao } from '@/components/revisoes';
import { CaixaEscolha } from '@/components/ui/caixa-escolha';
import { useFiltros } from '@/hooks/use-filtros';
import { usePode } from '@/hooks/use-pode';
import AppLayout from '@/layouts/app-layout';
import { type Opcao } from '@/types';
import { Head } from '@inertiajs/react';

interface Props {
    revisoes: Pagina<Revisao>;
    filtros: { estado: string };
    estados: Opcao[];
}

/** Os pedidos de revisão de nota da instituição: o director de curso decide os que estão por decidir. */
export default function Revisoes({ revisoes, filtros: iniciais, estados }: Props) {
    const pode = usePode();
    const { filtros, mudar } = useFiltros(route('revisoes.index'), iniciais);

    return (
        <AppLayout>
            <Head title="Revisões de nota" />
            <TituloPagina
                titulo="Revisões de nota"
                contagem={revisoes.total}
                descricao="A pauta publicada não se altera: corrige-se por revisão, que guarda a nota anterior, a nova, o pedido e a decisão."
            />
            <div className="mb-3">
                <CaixaEscolha value={filtros.estado} onChange={(e) => mudar('estado', e.target.value)} className="sm:max-w-52" aria-label="Estado">
                    <option value="todas">Todas</option>
                    {estados.map((e) => (
                        <option key={e.valor} value={e.valor}>
                            {e.rotulo}
                        </option>
                    ))}
                </CaixaEscolha>
            </div>
            <Bloco>
                {revisoes.data.length === 0 ? (
                    <p className="text-muted-foreground px-5 py-10 text-center text-[13.5px]">Não há pedidos de revisão com este filtro.</p>
                ) : (
                    <ListaRevisoes revisoes={revisoes.data} podeRever={pode('pautas.rever')} mostrarDisciplina />
                )}
                <Paginacao pagina={revisoes} />
            </Bloco>
        </AppLayout>
    );
}

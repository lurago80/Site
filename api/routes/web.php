<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Compras\ComprasController;
use App\Http\Controllers\Dashboard\DashboardController;
use App\Http\Controllers\Fiscal\GestaoFiscalController;
use App\Http\Controllers\Pdv\PdvController;
use App\Http\Controllers\SuperAdmin\SuperAdminController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Prefixo de rota configurável (ROUTE_PREFIX no .env)
|--------------------------------------------------------------------------
| Vazio em dev local (roda na raiz). Em deploys num subpath de domínio
| compartilhado com outros projetos - ex. TERMINAL02, atrás de Cloudflare
| Tunnel: www.in9vex.com.br/app - define-se ROUTE_PREFIX=app no .env
| daquele servidor. O Cloudflare Tunnel repassa o path como veio (não
| remove o prefixo), então o Laravel precisa reconhecê-lo aqui - ver
| App\Providers\AppServiceProvider::boot() para o lado dos links/assets
| gerados (route()/asset()/url()), e o SESSION_PATH no .env do servidor
| para o cookie de sessão não vazar para os outros projetos do domínio.
*/
Route::prefix(config('app.route_prefix'))->group(function () {

Route::get('/', function () {
    return view('welcome');
});

/*
|--------------------------------------------------------------------------
| Login único da plataforma (Escopo v2, seção 2.2)
|--------------------------------------------------------------------------
*/
Route::get('/login', [LoginController::class, 'mostrarFormulario'])->name('login');
Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:10,1');
Route::post('/logout', [LoginController::class, 'logout']);

Route::middleware('throttle:5,1')->group(function () {
    Route::get('/esqueci-senha', [PasswordResetController::class, 'mostrarFormularioEsqueci'])->name('password.request');
    Route::post('/esqueci-senha', [PasswordResetController::class, 'enviarLink'])->name('password.email');
    Route::get('/redefinir-senha/{token}', [PasswordResetController::class, 'mostrarFormularioRedefinir'])->name('password.reset');
    Route::post('/redefinir-senha', [PasswordResetController::class, 'redefinir'])->name('password.update');
});

/*
|--------------------------------------------------------------------------
| Painel de gestão fiscal (sistema interno)
|--------------------------------------------------------------------------
| O tenant vem sempre do usuário autenticado (ver SetTenantContext) - o
| {empresa} na URL é só cosmético/legível, não decide o contexto.
*/
Route::get('/documento-fiscal/{documentoId}/publico', [GestaoFiscalController::class, 'visualizarPublico'])
    ->middleware('signed:relative')->name('documento-fiscal.publico');

Route::middleware(['auth', 'tenant', 'nao_somente_pdv'])->prefix('fiscal/{empresa}')->group(function () {
    Route::get('/painel', function (string $empresa) {
        return view('fiscal.painel', ['empresaSlug' => $empresa]);
    })->middleware('conta_ativa');

    Route::get('/relatorio', [GestaoFiscalController::class, 'relatorio']);
    Route::get('/vendas-nao-fiscais', [GestaoFiscalController::class, 'vendasNaoFiscais']);
    Route::get('/nfces-disponiveis-para-nfe', [GestaoFiscalController::class, 'nfcesDisponiveisParaNfe']);
    Route::post('/documentos/{documentoId}/enviar', [GestaoFiscalController::class, 'enviar']);
    Route::post('/documentos/{documentoId}/cancelar', [GestaoFiscalController::class, 'cancelar']);
    Route::post('/inutilizacoes', [GestaoFiscalController::class, 'inutilizar']);
    Route::post('/vendas/{vendaId}/importar', [GestaoFiscalController::class, 'importarVendaNaoFiscal']);
    Route::post('/nfces/{documentoNfceId}/importar-para-nfe', [GestaoFiscalController::class, 'importarVendaNfce']);
    Route::get('/nfe/opcoes', [GestaoFiscalController::class, 'opcoesNfe']);
    Route::post('/nfe', [GestaoFiscalController::class, 'emitirNfeAvulsa']);
    Route::post('/vendas/{vendaId}/nfe-pedido-loja', [GestaoFiscalController::class, 'emitirNfePedidoLoja']);
    Route::get('/documentos-elegiveis-devolucao', [GestaoFiscalController::class, 'documentosElegiveisDevolucao']);
    Route::get('/documentos/{documentoId}/itens-disponiveis-devolucao', [GestaoFiscalController::class, 'itensDisponiveisDevolucao']);
    Route::post('/documentos/{documentoId}/devolucao', [GestaoFiscalController::class, 'emitirDevolucao']);
    Route::get('/compras-elegiveis-devolucao', [GestaoFiscalController::class, 'comprasElegiveisDevolucao']);
    Route::get('/compras/{compraId}/itens-disponiveis-devolucao', [GestaoFiscalController::class, 'itensCompraDisponiveisDevolucao']);
    Route::post('/compras/{compraId}/devolucao', [GestaoFiscalController::class, 'emitirDevolucaoFornecedor']);
    Route::get('/documentos/{documentoId}/reimprimir', [GestaoFiscalController::class, 'reimprimir']);
    Route::get('/exportar/xmls', [GestaoFiscalController::class, 'exportarXmls']);
    Route::get('/exportar/relatorio-contador', [GestaoFiscalController::class, 'exportarRelatorioContador']);
});

/*
|--------------------------------------------------------------------------
| PDV (frente de caixa)
|--------------------------------------------------------------------------
| O tenant vem sempre do usuário autenticado - mesmo padrão do painel fiscal.
*/
Route::middleware(['auth', 'tenant'])->prefix('pdv/{empresa}')->group(function () {
    Route::get('/caixa', [PdvController::class, 'caixa'])->middleware('conta_ativa');
    Route::get('/produtos', [PdvController::class, 'produtos']);
    Route::get('/visitas', [PdvController::class, 'agenda']);
    Route::get('/vendedores', [PdvController::class, 'vendedores']);
    Route::post('/vendedores', [PdvController::class, 'criarVendedor']);
    Route::get('/atendentes', [PdvController::class, 'atendentes']);
    Route::get('/indicacoes', [PdvController::class, 'indicacoes']);
    Route::get('/formas-pagamento', [PdvController::class, 'formasPagamento']);
    Route::get('/bandeiras-cartao', [PdvController::class, 'bandeirasCartao']);
    Route::get('/descontos', [PdvController::class, 'descontos']);
    Route::post('/vendas', [PdvController::class, 'finalizar']);
    Route::get('/vendas-do-dia', [PdvController::class, 'vendasDoDia']);
    Route::get('/vendas/{vendaId}', [PdvController::class, 'mostrarVenda']);
    Route::post('/vendas/{vendaId}/cancelar', [PdvController::class, 'cancelarVenda']);
    Route::post('/documentos/{documentoId}/enviar', [GestaoFiscalController::class, 'enviar']);
    Route::get('/documentos/{documentoId}/cupom', [GestaoFiscalController::class, 'reimprimir']);

    Route::get('/caixa-status', [PdvController::class, 'caixaStatus']);
    Route::post('/caixa-abrir', [PdvController::class, 'caixaAbrir']);
    Route::post('/caixa-fechar', [PdvController::class, 'caixaFechar']);
    Route::post('/caixa-sangria', [PdvController::class, 'caixaSangria']);
    Route::post('/caixa-suprimento', [PdvController::class, 'caixaSuprimento']);
    Route::get('/caixa-resumo', [PdvController::class, 'caixaResumo']);
    Route::get('/caixa-extrato', [PdvController::class, 'caixaExtrato']);
    Route::get('/caixa-extrato-impressao', [PdvController::class, 'caixaExtratoImpressao']);

    Route::get('/visitas-pagas', [PdvController::class, 'visitasPagas']);
    Route::get('/verificar', [PdvController::class, 'verificarTicket'])->middleware('conta_ativa');
    Route::get('/verificar/{vendaId}', [PdvController::class, 'buscarTicket']);
    Route::post('/verificar/{vendaId}/check-in', [PdvController::class, 'confirmarCheckIn']);
    Route::post('/verificar/{vendaId}/indicacao', [PdvController::class, 'atualizarIndicacao']);
});

/*
|--------------------------------------------------------------------------
| Dashboard administrativo (cadastros, agenda, financeiro, relatórios)
|--------------------------------------------------------------------------
| O tenant vem sempre do usuário autenticado - mesmo padrão dos demais.
*/
Route::middleware(['auth', 'tenant', 'nao_somente_pdv'])->prefix('dashboard/{empresa}')->group(function () {
    Route::get('/painel', [DashboardController::class, 'painel'])->middleware('conta_ativa');
    Route::get('/indicadores', [DashboardController::class, 'indicadores']);

    Route::get('/visitas', [DashboardController::class, 'agenda']);
    Route::post('/visitas', [DashboardController::class, 'criarAgenda']);
    Route::put('/visitas/{agendaId}', [DashboardController::class, 'atualizarAgenda']);
    Route::delete('/visitas/{agendaId}', [DashboardController::class, 'excluirAgenda']);

    Route::get('/produtos', [DashboardController::class, 'produtos']);
    Route::get('/inventario-historico', [DashboardController::class, 'inventarioHistorico']);
    Route::get('/inventario-historico-datas', [DashboardController::class, 'inventarioDatasDisponiveis']);
    Route::post('/produtos', [DashboardController::class, 'criarProduto']);
    Route::put('/produtos/{produtoId}', [DashboardController::class, 'atualizarProduto']);
    Route::get('/produtos/{produtoId}/variacoes', [DashboardController::class, 'variacoesProduto']);
    Route::post('/produtos/{produtoId}/variacoes', [DashboardController::class, 'criarVariacaoProduto']);
    Route::put('/produtos/{produtoId}/variacoes/{variacaoId}', [DashboardController::class, 'atualizarVariacaoProduto']);
    Route::delete('/produtos/{produtoId}/variacoes/{variacaoId}', [DashboardController::class, 'excluirVariacaoProduto']);
    Route::delete('/produtos/{produtoId}', [DashboardController::class, 'excluirProduto']);
    Route::get('/produtos/{produtoId}/kit', [DashboardController::class, 'kitProduto']);
    Route::put('/produtos/{produtoId}/kit', [DashboardController::class, 'atualizarKitProduto']);
    Route::post('/produtos/{produtoId}/ajuste-estoque', [DashboardController::class, 'criarAjusteEstoque']);
    Route::get('/ajustes-estoque-relatorio', [DashboardController::class, 'relatorioAjustesEstoque']);
    Route::get('/tab-cclasstrib', [DashboardController::class, 'tabClassTrib']);
    Route::get('/tab-ccredpres', [DashboardController::class, 'tabCredPres']);

    Route::get('/clientes', [DashboardController::class, 'clientes']);
    Route::post('/clientes', [DashboardController::class, 'criarCliente']);
    Route::put('/clientes/{clienteId}', [DashboardController::class, 'atualizarCliente']);

    Route::get('/vendedores', [DashboardController::class, 'vendedores']);
    Route::post('/vendedores', [DashboardController::class, 'criarVendedor']);
    Route::put('/vendedores/{vendedorId}', [DashboardController::class, 'atualizarVendedor']);
    Route::get('/vendedores-relatorio', [DashboardController::class, 'relatorioVendedores']);
    Route::get('/vendedores-itens-relatorio', [DashboardController::class, 'relatorioItensPorVendedor']);
    Route::get('/indicacoes-relatorio', [DashboardController::class, 'relatorioIndicacoes']);
    Route::get('/visitas-relatorio', [DashboardController::class, 'relatorioVisitas']);
    Route::get('/cortesia-consumo-interno-relatorio', [DashboardController::class, 'relatorioCortesiaConsumoInterno']);

    Route::get('/atendentes', [DashboardController::class, 'atendentes']);
    Route::post('/atendentes', [DashboardController::class, 'criarAtendente']);
    Route::put('/atendentes/{atendenteId}', [DashboardController::class, 'atualizarAtendente']);
    Route::get('/atendentes-relatorio', [DashboardController::class, 'relatorioAtendentes']);
    Route::get('/atendentes-itens-relatorio', [DashboardController::class, 'relatorioItensPorAtendente']);
    Route::get('/descontos-relatorio', [DashboardController::class, 'relatorioDescontos']);
    Route::get('/cancelamentos-relatorio', [DashboardController::class, 'relatorioCancelamentos']);
    Route::get('/alertas', [DashboardController::class, 'alertas']);
    Route::post('/alertas/marcar-lidas', [DashboardController::class, 'marcarAlertasLidas']);

    Route::get('/fornecedores', [DashboardController::class, 'fornecedores']);
    Route::post('/fornecedores', [DashboardController::class, 'criarFornecedor']);
    Route::put('/fornecedores/{fornecedorId}', [DashboardController::class, 'atualizarFornecedor']);

    Route::get('/compras', [ComprasController::class, 'index']);
    Route::post('/compras', [ComprasController::class, 'store']);
    Route::post('/compras/importar-xml', [ComprasController::class, 'importarXml']);
    Route::get('/compras/{compraId}', [ComprasController::class, 'show']);
    Route::put('/compras/{compraId}', [ComprasController::class, 'atualizar']);
    Route::put('/compras/{compraId}/itens/{itemId}/vincular', [ComprasController::class, 'vincularItem']);
    Route::put('/compras/{compraId}/itens/{itemId}', [ComprasController::class, 'atualizarItem']);
    Route::delete('/compras/{compraId}/itens/{itemId}', [ComprasController::class, 'excluirItem']);
    Route::put('/compras/{compraId}/confirmar', [ComprasController::class, 'confirmar']);
    Route::put('/compras/{compraId}/cancelar', [ComprasController::class, 'cancelar']);

    Route::get('/contas-pagar', [DashboardController::class, 'contasPagar']);
    Route::post('/contas-pagar', [DashboardController::class, 'criarContaPagar']);
    Route::put('/contas-pagar/{contaId}', [DashboardController::class, 'atualizarContaPagar']);
    Route::put('/contas-pagar/{contaId}/pagar', [DashboardController::class, 'marcarContaPagarPaga']);
    Route::put('/contas-pagar/{contaId}/estornar', [DashboardController::class, 'estornarContaPagarPaga']);
    Route::get('/contas-pagar-relatorio', [DashboardController::class, 'relatorioContasPagar']);
    Route::post('/pagamentos-diretos', [DashboardController::class, 'criarPagamento']);
    Route::get('/pagamentos-diretos', [DashboardController::class, 'pagamentos']);

    Route::get('/contas-receber', [DashboardController::class, 'contasReceber']);
    Route::post('/contas-receber', [DashboardController::class, 'criarContaReceber']);
    Route::put('/contas-receber/{contaId}', [DashboardController::class, 'atualizarContaReceber']);
    Route::put('/contas-receber/{contaId}/pagar', [DashboardController::class, 'marcarContaReceberPaga']);
    Route::put('/contas-receber/{contaId}/estornar', [DashboardController::class, 'estornarContaReceberPaga']);

    Route::get('/grupos', [DashboardController::class, 'grupos']);
    Route::post('/grupos', [DashboardController::class, 'criarGrupo']);
    Route::put('/grupos/{grupoId}', [DashboardController::class, 'atualizarGrupo']);
    Route::get('/grupos-relatorio', [DashboardController::class, 'relatorioGrupos']);

    Route::get('/plano-contas', [DashboardController::class, 'planoContas']);
    Route::post('/plano-contas', [DashboardController::class, 'criarPlanoContas']);
    Route::put('/plano-contas/{planoContaId}', [DashboardController::class, 'atualizarPlanoContas']);
    Route::get('/plano-contas-relatorio', [DashboardController::class, 'relatorioPlanoContas']);
    Route::get('/resultado-relatorio', [DashboardController::class, 'relatorioResultado']);
    Route::get('/balancete-impressao', [DashboardController::class, 'balanceteImpressao']);

    Route::get('/fechamento-mensal-preview', [DashboardController::class, 'fechamentoMensalPreview']);
    Route::post('/fechamento-mensal', [DashboardController::class, 'fechamentoMensalConfirmar']);
    Route::get('/fechamentos-mensais', [DashboardController::class, 'fechamentosMensais']);

    Route::get('/transferencias-plano-contas', [DashboardController::class, 'transferenciasPlanoContas']);
    Route::post('/transferencias-plano-contas', [DashboardController::class, 'transferenciaPlanoContasCriar']);

    // Cancelamento de pedidos pela retaguarda - reaproveita o mesmo serviço do PDV
    // (valida perfil, motivo, estorna estoque/caixa/NFC-e); só não tem rota aqui ainda.
    Route::post('/vendas/{vendaId}/cancelar', [PdvController::class, 'cancelarVenda']);

    Route::get('/vendas-relatorio', [DashboardController::class, 'relatorioVendas']);
    Route::get('/vendas-por-especie-relatorio', [DashboardController::class, 'relatorioVendasPorEspecie']);
    Route::get('/itens-vendidos-relatorio', [DashboardController::class, 'relatorioItensVendidos']);
    Route::get('/produtos-mais-vendidos-relatorio', [DashboardController::class, 'relatorioProdutosMaisVendidos']);
    Route::get('/produtos-com-kits-abertos-relatorio', [DashboardController::class, 'relatorioProdutosComKitsAbertos']);
    Route::get('/produtos-vendidos-relatorio', [DashboardController::class, 'relatorioProdutosVendidos']);
    Route::get('/curva-abc-relatorio', [DashboardController::class, 'relatorioCurvaAbc']);
    Route::get('/lucratividade-relatorio', [DashboardController::class, 'relatorioLucratividade']);
    Route::get('/entrada-notas-relatorio', [DashboardController::class, 'relatorioEntradaNotas']);
    Route::get('/exportar/produtos', [DashboardController::class, 'exportarRelatorioProdutos']);

    Route::get('/bancos', [DashboardController::class, 'bancos']);
    Route::post('/bancos', [DashboardController::class, 'criarBanco']);
    Route::put('/bancos/{bancoId}', [DashboardController::class, 'atualizarBanco']);
    Route::post('/bancos/{bancoId}/movimentos', [DashboardController::class, 'lancarMovimentoBancario']);
    Route::get('/bancos/{bancoId}/extrato', [DashboardController::class, 'extratoBanco']);

    Route::get('/usuarios', [DashboardController::class, 'usuarios']);
    Route::post('/usuarios', [DashboardController::class, 'criarUsuario']);
    Route::put('/usuarios/{usuarioId}', [DashboardController::class, 'atualizarUsuario']);

    Route::get('/config-fiscal', [DashboardController::class, 'configFiscal']);
    Route::put('/config-fiscal', [DashboardController::class, 'atualizarConfigFiscal']);

    Route::get('/certificado', [DashboardController::class, 'certificado']);
    Route::post('/certificado', [DashboardController::class, 'salvarCertificado']);

    Route::get('/formas-pagamento', [DashboardController::class, 'formasPagamento']);
    Route::post('/formas-pagamento', [DashboardController::class, 'criarFormaPagamento']);
    Route::put('/formas-pagamento/{formaId}', [DashboardController::class, 'atualizarFormaPagamento']);
    Route::get('/bandeiras-cartao', [DashboardController::class, 'bandeirasCartao']);
    Route::post('/bandeiras-cartao', [DashboardController::class, 'criarBandeiraCartao']);
    Route::put('/bandeiras-cartao/{bandeiraId}', [DashboardController::class, 'atualizarBandeiraCartao']);

    Route::get('/cupons', [DashboardController::class, 'cupons']);
    Route::post('/cupons', [DashboardController::class, 'criarCupom']);
    Route::put('/cupons/{cupomId}', [DashboardController::class, 'atualizarCupom']);
    Route::get('/cupons-lote', [DashboardController::class, 'cuponsLote']);

    Route::get('/descontos-pdv', [DashboardController::class, 'descontosPdv']);
    Route::post('/descontos-pdv', [DashboardController::class, 'criarDescontoPdv']);
    Route::put('/descontos-pdv/{descontoId}', [DashboardController::class, 'atualizarDescontoPdv']);

    Route::get('/config-loja', [DashboardController::class, 'configLoja']);
    Route::put('/config-loja', [DashboardController::class, 'atualizarConfigLoja']);

    Route::get('/pedidos-loja', [DashboardController::class, 'pedidosLoja']);
    Route::put('/pedidos-loja/{vendaId}/envio', [DashboardController::class, 'atualizarEnvioPedidoLoja']);

    Route::get('/config-frete', [DashboardController::class, 'configFrete']);
    Route::put('/config-frete', [DashboardController::class, 'atualizarConfigFrete']);

    Route::get('/config-operacional', [DashboardController::class, 'configOperacional']);
    Route::put('/config-operacional', [DashboardController::class, 'atualizarConfigOperacional']);

    Route::get('/config-pagamento', [DashboardController::class, 'configPagamento']);
    Route::put('/config-pagamento', [DashboardController::class, 'atualizarConfigPagamento']);
    Route::get('/config-whatsapp', [DashboardController::class, 'configWhatsapp']);
    Route::put('/config-whatsapp', [DashboardController::class, 'atualizarConfigWhatsapp']);
    Route::get('/whatsapp-baileys/status', [DashboardController::class, 'baileysStatus']);
    Route::post('/whatsapp-baileys/iniciar', [DashboardController::class, 'baileysIniciar']);
    Route::post('/whatsapp-baileys/desconectar', [DashboardController::class, 'baileysDesconectar']);
});

/*
|--------------------------------------------------------------------------
| Painel Super Admin (uso interno da equipe da plataforma)
|--------------------------------------------------------------------------
| Restrito a usuários com perfil super_admin - ver EnsureSuperAdmin.
*/
Route::middleware(['auth', 'tenant', 'super_admin'])->prefix('superadmin')->group(function () {
    Route::get('/painel', [SuperAdminController::class, 'painel']);
    Route::get('/empresas', [SuperAdminController::class, 'empresas']);
    Route::post('/empresas', [SuperAdminController::class, 'criarEmpresa']);
    Route::put('/empresas/{empresaId}', [SuperAdminController::class, 'atualizarEmpresa']);
    Route::post('/empresas/{empresaId}/usuarios', [SuperAdminController::class, 'criarUsuarioEmpresa']);
    Route::get('/planos', [SuperAdminController::class, 'planos']);
    Route::post('/planos', [SuperAdminController::class, 'criarPlano']);
    Route::put('/planos/{planoId}', [SuperAdminController::class, 'atualizarPlano']);
    Route::get('/assinaturas', [SuperAdminController::class, 'assinaturas']);
    Route::post('/assinaturas', [SuperAdminController::class, 'criarAssinatura']);
    Route::put('/assinaturas/{assinaturaId}', [SuperAdminController::class, 'atualizarStatusAssinatura']);
    Route::put('/assinaturas/{assinaturaId}/baixar', [SuperAdminController::class, 'baixarAssinaturaManual']);
    Route::get('/config-assinatura', [SuperAdminController::class, 'configAssinatura']);
    Route::put('/config-assinatura', [SuperAdminController::class, 'atualizarConfigAssinatura']);

    Route::get('/ibpt/status', [SuperAdminController::class, 'ibptStatus']);
    Route::post('/ibpt/importar', [SuperAdminController::class, 'importarIbpt']);
    Route::get('/ibpt/buscar', [SuperAdminController::class, 'buscarIbpt']);

    Route::get('/cfops', [SuperAdminController::class, 'cfops']);
    Route::post('/cfops', [SuperAdminController::class, 'criarCfop']);
    Route::put('/cfops/{cfopId}', [SuperAdminController::class, 'atualizarCfop']);
    Route::post('/cfops/importar-padrao', [SuperAdminController::class, 'importarCfopPadrao']);
});

/*
|--------------------------------------------------------------------------
| Fallback de assets estáticos sob /app
|--------------------------------------------------------------------------
| Com o site montado num subpath, o servidor PHP embutido (php artisan
| serve) não acha fisicamente "public/app/css/x.css" - o arquivo real
| está em "public/css/x.css". Essa rota serve os arquivos de public/
| respeitando o prefixo da URL, sem precisar duplicar/symlinkar nada.
| Fica por último no arquivo de propósito - só entra em ação se nenhuma
| rota nomeada acima já tiver capturado o path.
*/
Route::get('/{caminho}', function (string $caminho) {
    $arquivo = public_path($caminho);
    $realArquivo = realpath($arquivo) ?: '';

    // "public/storage" é um link simbólico (storage:link) apontando para
    // storage/app/public, fora de public/ por design - o realpath resolvido
    // não começa com realpath(public_path()), então o check abaixo precisa
    // aceitar também esse destino, senão todo upload (imagem de produto etc.)
    // vira 404 quando servido por essa rota de fallback.
    $dentroDoPublic = str_starts_with($realArquivo, realpath(public_path()));
    $dentroDoStorageLink = str_starts_with($realArquivo, realpath(storage_path('app/public')) ?: "\0");

    abort_unless(
        ($dentroDoPublic || $dentroDoStorageLink) && is_file($arquivo),
        404
    );

    // response()->file() detecta o Content-Type via fileinfo, que erra
    // para .css/.js puro-texto (devolve text/plain) - navegadores
    // recusam aplicar CSS/JS servido com o MIME errado, então mapeamos
    // as extensões mais comuns explicitamente em vez de confiar nele.
    $mimesPorExtensao = [
        'css' => 'text/css',
        'js' => 'application/javascript',
        'json' => 'application/json',
        'svg' => 'image/svg+xml',
        'ico' => 'image/x-icon',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
    ];
    $extensao = strtolower(pathinfo($arquivo, PATHINFO_EXTENSION));

    return response()->file($arquivo, array_filter([
        'Content-Type' => $mimesPorExtensao[$extensao] ?? null,
    ]));
})->where('caminho', '.*\..+');

});

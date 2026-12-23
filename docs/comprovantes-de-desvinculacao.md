# Comprovantes de desvinculação de ativos

## Operação da TI

Em **Retornar Ativo**, confira a pessoa indicada, escolha o motivo e marque **Confirmei o recebimento físico do equipamento** somente se a entrega aconteceu. Confirme a baixa. O atalho na mensagem de sucesso e o botão **Comprovantes de desvinculação** no cadastro do ativo ou da pessoa levam ao histórico.

**Abrir PDF** permite visualizar e imprimir. **Baixar PDF** entrega a mesma via para repasse manual. A identificação de quem registrou a baixa é preservada. O acesso ao documento usa a sessão autenticada e dispensa assinatura. O serviço de comprovantes não envia mensagens. As notificações anteriores de movimentação continuam sujeitas às configurações do sistema.

Quando não há confirmação expressa de recebimento, o texto atesta apenas o encerramento daquele vínculo. Uma transferência, recusa, mudança de status, importação, exclusão ou operação em lote por si só não comprova devolução física. Não há emissão retroativa ao instalar a migração, importar um histórico ou mesclar usuários.

## Acesso e integridade

- A TI precisa da permissão de check-in para consultar ou baixar pela área administrativa. O acesso pelo cadastro também exige permissão de leitura desse cadastro. No modo multiempresa, a consulta administrativa considera as empresas históricas do titular e do ativo. Confira as permissões de quem executa baixas em lote, que agora exigem check-in por ativo.
- Em **Meus comprovantes**, cada pessoa acessa somente o próprio histórico, mesmo depois de uma nova atribuição do ativo.
- Cada registro grava o protocolo, data efetiva, emissão, motivo, confirmação física, operador e dados da pessoa e do ativo no momento da baixa. A chave única identifica o ciclo de atribuição. A baixa e o registro são persistidos na mesma transação.
- A geração do PDF ocorre após a confirmação da transação. Em caso de interrupção ou falha, a TI pode usar **Gerar novamente**. Não repita a baixa. Quando o arquivo já está disponível, a segunda via reutiliza os bytes originais.
- A página de conferência do QR Code permite comparar o protocolo e o SHA-256 do arquivo original. Ela não revela os dados do titular nem fornece o PDF. A URL pública usa a origem configurada em `APP_URL`. A conferência não substitui uma assinatura digital.

## Integrações e manutenção

Os caminhos de check-in da API por ID ou etiqueta aceitam os campos opcionais `return_reason`, `physically_received` e `assignment_version`. Os valores de motivo aceitos são `return`, `replacement`, `transfer`, `termination`, `correction` e `other`. Sem confirmação explícita, o recebimento físico fica sem confirmação. O formulário web envia a versão do vínculo para rejeitar uma tela antiga após reatribuição. Clientes legados sem o campo continuam compatíveis. Uma data retroativa informada sem horário é exibida sem horário.

A migração cria `asset_return_receipts` e `asset_return_documents`. A segunda tabela guarda o PDF original em Base64, separado da listagem e dos termos de aceite. Incluir as duas tabelas no backup. Uma reversão que execute `down()` remove ambas as tabelas e seus documentos. Em um ambiente com comprovantes reais, preservar essas tabelas ao reverter o código e validar o backup antes de qualquer mudança de esquema.

## Verificação local

Use um banco descartável exclusivo para PHPUnit. Execute `php vendor/bin/phpunit tests/Feature/AssetReturns` e as suítes relacionadas de check-in, checkout, desligamento, importação, edição, exclusão e termos de aceite. Na homologação, simule a devolução física, a desvinculação sem recebimento e a reatribuição. Confira o acesso pelo titular anterior e a negativa para o novo titular. Verifique a segunda via e compare o hash com a página aberta pelo QR Code.

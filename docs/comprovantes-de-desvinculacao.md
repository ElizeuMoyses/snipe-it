# Comprovantes de desvinculação de ativos

## Operação da TI

Em **Retornar Ativo**, confira a pessoa indicada, escolha o motivo e marque **Confirmei o recebimento físico do equipamento** somente se a entrega aconteceu. Confirme a baixa. O atalho na mensagem de sucesso e o botão **Comprovantes de desvinculação** no cadastro do ativo ou da pessoa levam ao histórico.

**Abrir PDF** permite visualizar e imprimir. **Baixar PDF** entrega a mesma via para repasse manual. A identificação de quem registrou a baixa é preservada. O acesso ao documento usa a sessão autenticada e dispensa assinatura. O serviço de comprovantes não envia mensagens. As notificações anteriores de movimentação continuam sujeitas às configurações do sistema.

Quando não há confirmação expressa de recebimento, o texto atesta apenas o encerramento daquele vínculo. Uma transferência, recusa, mudança de status, importação, exclusão ou operação em lote por si só não comprova devolução física. Não há emissão retroativa ao instalar a migração, importar um histórico ou mesclar usuários.

## Acesso e integridade

- A TI precisa da permissão de check-in para consultar ou baixar pela área administrativa. O acesso pelo cadastro também exige permissão de leitura desse cadastro. No modo multiempresa, a consulta administrativa considera as empresas históricas do titular e do ativo. Confira as permissões de quem executa baixas em lote, que agora exigem check-in por ativo.
- Em **Meus comprovantes**, cada pessoa acessa somente o próprio histórico, mesmo depois de uma nova atribuição do ativo.
- Cada registro grava o protocolo, data efetiva, emissão, motivo, confirmação física, operador e dados da pessoa e do ativo no momento da baixa. A chave única identifica o ciclo de atribuição. A baixa e o registro são persistidos na mesma transação.
- A geração do PDF ocorre após a confirmação da transação. Se a primeira emissão falhar ou ficar pendente, a TI pode usar **Gerar novamente** na lista de comprovantes. A segunda via reutiliza os bytes originais. Se o PDF emitido estiver ausente ou corrompido, a lista e a conferência pública indicam indisponibilidade até a restauração.
- A página de conferência do QR Code permite comparar o protocolo e o SHA-256 do arquivo original. Ela não revela os dados do titular nem fornece o PDF. A URL pública usa a origem configurada em `APP_URL`. A conferência não substitui uma assinatura digital.

## Integrações e manutenção

A consulta de ativos por ID, etiqueta ou listagem fornece `assignment_version`. Para confirmar o recebimento físico na API, envie `physically_received=true` e a versão obtida ao identificar o vínculo. A API rejeita a confirmação sem versão ou com uma versão vencida. Confira o titular novamente antes de reenviar. A baixa administrativa simples e a baixa rápida continuam disponíveis sem confirmação física. A versão é opcional nesses pedidos da API e, quando enviada, é validada. O motivo `return_reason` pode ser `return`, `replacement`, `transfer`, `termination`, `correction` ou `other`.

O formulário de baixa e a edição de status que encerra o vínculo exigem a versão atual e a permissão de check-in. O check-in rejeita datas futuras ou anteriores ao início conhecido do vínculo. Uma data retroativa informada sem horário aparece sem horário no comprovante.

## Termos de responsabilidade já assinados

A assinatura e a baixa de um ativo usam a mesma ordem de travas no banco. O sistema cancela somente pendências do tipo, item e titular correspondentes. Um aceite concluído não deve ser excluído. Novos PDFs e assinaturas usam nomes exclusivos por aceite. A importação de histórico não pode substituir uma atribuição ativa. Antes de tratar pendências antigas do mesmo titular e ativo, confira no histórico se pertencem ao ciclo vigente, pois as versões anteriores não registravam a versão do vínculo em cada aceite.

Em **Relatórios > Assinaturas EULA**, a exportação de TI usa o PDF arquivado quando há um original. Em termos antigos guardados apenas como texto e imagem de assinatura, o arquivo é identificado como cópia reconstituída. Os dados cadastrais nessa cópia refletem a consulta no momento da exportação. A ausência de um original esperado impede a exportação individual ou do lote afetado. Restaure o arquivo correspondente a partir de backup. A exclusão lógica do cadastro não reabre a identificação pública do ex-colaborador.

Inclua no backup o banco e as pastas privadas `signatures`, `eula-receipts` e `eula-pdfs`. Compare os arquivos e os registros antes e depois de qualquer migração e valide a recuperação no ambiente de teste.

## Backup e recuperação de comprovantes

A migração cria `asset_return_receipts` e `asset_return_documents`. A segunda tabela guarda o PDF original em Base64, separado da listagem e dos termos de aceite. Incluir as duas tabelas no backup. Uma reversão que execute `down()` remove ambas as tabelas e seus documentos. Em um ambiente com comprovantes reais, preservar essas tabelas ao reverter o código e validar o backup antes de qualquer mudança de esquema.

Para recuperar um PDF emitido, localize o protocolo e o registro correspondente em uma cópia isolada do backup. Decodifique o campo `asset_return_documents.pdf_base64` em um arquivo PDF local. Execute o comando com acesso autorizado ao ambiente que guarda o comprovante e ao arquivo recuperado.

```sh
php artisan snipeit:restore-asset-return-receipt PROTOCOLO /caminho/privado/original.pdf
```

O comando exige que o SHA-256 do PDF coincida com o do protocolo emitido. A restauração preserva o protocolo, a data de emissão, os dados da baixa e o hash já registrado. Confirme a disponibilidade no QR Code e baixe a segunda via.

## Verificação local

Use um banco descartável exclusivo para PHPUnit. Execute `php vendor/bin/phpunit tests/Feature/AssetReturns` e as suítes relacionadas de check-in, checkout, desligamento, importação, edição, exclusão e termos de aceite. Na homologação, simule a devolução física, a desvinculação sem recebimento e a reatribuição. Confira o acesso pelo titular anterior e a negativa para o novo titular. Verifique a segunda via e compare o hash com a página aberta pelo QR Code.

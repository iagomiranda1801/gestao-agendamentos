# Transcrição de áudio pelo OpenRouter

## Implantação

1. Antes de aplicar a migração, rode `php artisan audio:review-access` com o código atualizado. O relatório identifica empresas com histórico de transcrição e pode ser executado depois da atualização. Os bots que não armazenavam histórico podem ficar fora da lista. Confira também os atendimentos de WhatsApp ativos.
2. Migre o banco e gere os arquivos de interface com `npm run build`. Reinicie os processos de fila após a publicação. O módulo começa desativado, inclusive para clientes existentes. A mudança não define preços nem emite faturas.
3. Em **Admin → Empresas → Editar → Módulos**, marque **Transcrição de Áudio**. Selecione o pagador, modelo, canais, segundos por mensagem, minutos mensais e alertas. Salve e teste em uma empresa piloto antes de ampliar a liberação.
4. No painel **Admin → Operação → Consumo de IA**, confira o mês, o canal e a chave que recebeu a cobrança. O custo em USD é o campo `usage.cost` das transcrições. O painel sinaliza valores ausentes e não inclui o custo do modelo de conversa. O uso mensal é comparado com a franquia atual, inclusive ao consultar meses anteriores.

## Configuração e funcionamento

- **Empresa** usa a chave de áudio exclusiva, salva criptografada, ou a chave de atendimento da própria empresa se o provedor for OpenRouter e não houver chave exclusiva. **Plataforma** usa somente `OPENROUTER_API_KEY`. Uma falha nunca muda o pagador. A remoção do módulo pelo Admin redefine a seleção para Empresa.
- `OPENROUTER_AUDIO_MODEL` define o modelo padrão. O catálogo público é filtrado por entrada de áudio e saída de texto. A compatibilidade com cada formato depende do modelo. `OPENROUTER_FFMPEG_PATH` é opcional para converter formatos recusados em MP3.
- `WHATSAPP_AUDIO_ENABLED` é o interruptor geral dos dois canais. `WHATSAPP_AUDIO_MAX_SECONDS` e `WHATSAPP_AUDIO_MAX_BYTES` definem os limites do servidor. O padrão é 180 segundos e 10 MiB. No WhatsApp a duração vem da Evolution. Sem uma duração positiva ou com excesso de tamanho, a mensagem não é enviada ao modelo.
- **WhatsApp** exige o módulo correspondente e o fluxo de atendimento ativo. **Assistente IA** exige o módulo do assistente e acesso às operações ou aos guias. A transcrição pode usar uma chave diferente da configuração de conversa. Preparar formulários usa o provedor de conversa da empresa. Os guias exigem liberação própria.
- O navegador precisa de HTTPS ou localhost, permissão de microfone e suporte a MediaRecorder e Web Audio. O áudio é convertido para WAV mono a 16 kHz, com duração conferida no servidor. Para 180 segundos, o servidor HTTP e o PHP precisam aceitar cerca de 5,8 MB por requisição. O texto pode ser revisado antes de abrir o formulário. Salvar ou pagar exige ação do usuário.
- A franquia é compartilhada pelos dois canais. As reservas bloqueiam saldo enquanto a requisição está em curso e expiram após dez minutos. Só transcrições bem-sucedidas descontam segundos. Uma resposta inaudível pode ter custo no provedor. A renovação ocorre no primeiro dia do mês no fuso da empresa. Administradores ativos da empresa e da plataforma recebem alertas internos quando o uso cruza 80% ou 100%. Se a mesma transcrição cruzar ambos os limites, prevalece o aviso de 100%.
- O relatório de consumo não armazena gravações, números de telefone, chaves nem textos. Cada fluxo continua seguindo suas regras de histórico. O comando de voz não salva um arquivo de áudio permanente.

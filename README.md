# SSP Inventory Update

Sistema de gestão e cruzamento de inventário de telas digitais (DOOH) para integração com SSPs.

## Funcionalidades

- **Importação de Excel** — Invian (por rede), OnSign e Planning com identificação automática da base
- **Detecção de alterações** — Novos registros, modificações e remoções com fluxo de aprovação
- **Normalização / Cruzamento** — Vincula telas OnSign e Invian ao Planning
- **Motor de regras** — Fórmulas tipo Excel para mapeamento automático
- **Aprendizado** — Sistema memoriza mapeamentos manuais para uso futuro
- **Pesquisa unificada** — Busca em qualquer base com dados vinculados
- **Exportação SSP** — Adsmovil, Hivestack (Perion), Admooh e Outcon

## Requisitos

- PHP 8.1+
- MySQL 5.7+ / MariaDB 10.3+
- Composer
- Apache com mod_rewrite (ou Nginx equivalente)

## Instalação

```bash
# 1. Instalar dependências
composer install

# 2. Criar banco de dados e tabelas
php database/install.php

# 3. Configurar Apache
# Aponte o DocumentRoot para a pasta public/
# Exemplo: DocumentRoot "C:/srv/src/ssp_inventory_update/public"
```

### Servidor embutido PHP (desenvolvimento)

```bash
composer install
php database/install.php
php -S localhost:8080 -t public public/router.php
```

Acesse: http://localhost:8080

Edite `config/database.php` se necessário:

| Parâmetro | Valor padrão |
|-----------|-------------|
| Host      | localhost   |
| Database  | ssp_inventory |
| Usuário   | theled      |
| Senha     | abc@1234Led. |

## Estrutura

```
public/           → Frontend + API (DocumentRoot)
  index.html      → Interface web
  api/index.php   → REST API
  assets/         → CSS e JavaScript
src/              → Classes PHP
  ImportService   → Upload e importação
  MatchingService → Cruzamento de bases
  RuleEngine      → Motor de fórmulas
  Ssp/            → Exportadores por SSP
config/           → Configurações
database/         → Schema SQL e instalador
storage/          → Uploads e exportações
invian/           → Arquivos de exemplo Invian
onsign/           → Arquivo de exemplo OnSign
planning/         → Arquivo de exemplo Planning
SSPs/             → Templates de exportação
```

## Uso

1. Acesse `http://localhost/` (ou seu virtual host)
2. **Importar** — Envie planilhas Excel; o sistema identifica a base automaticamente
3. **Alterações** — Revise mudanças detectadas e aprove ou rejeite
4. **Normalização** — Execute auto-match ou vincule manualmente telas sem correspondência
5. **Regras** — Crie fórmulas para automatizar cruzamentos (ex: `REGEX({Nome do Player}, "(\d{4}-[A-Z]{3}-T\d{2})")`)
6. **Exportar SSP** — Gere planilhas no formato de cada SSP

## API Endpoints

| Método | Endpoint | Descrição |
|--------|----------|-----------|
| GET | /api/dashboard | Estatísticas gerais |
| POST | /api/upload | Upload de Excel |
| POST | /api/import/approve | Aprovar importação |
| POST | /api/import/reject | Rejeitar importação |
| GET | /api/normalize | Relatório de cruzamento |
| POST | /api/match/auto | Auto-match |
| POST | /api/match/learn | Aprender mapeamento |
| GET | /api/search?q= | Pesquisar telas |
| POST | /api/rules | Criar regra |
| POST | /api/rules/test | Testar fórmula |
| POST | /api/export | Exportar para SSP |

## Fórmulas de Regras

Variáveis entre chaves referenciam colunas da planilha:

```
REGEX({Nome do Player}, "(\d{4}-[A-Z]{3}-T\d{2})")
CONCAT({Unidade}, "-", {Face})
UPPER(LEFT({Nome do Player}, 15))
EXTRACT({Unidade}, "(\d{4}-[A-Z]+)")
```

Funções disponíveis: `UPPER`, `LOWER`, `TRIM`, `LEFT`, `RIGHT`, `MID`, `REPLACE`, `CONCAT`, `REGEX`, `EXTRACT`

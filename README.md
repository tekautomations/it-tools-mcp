# IT tools by TekAutomations (MCP server)

Twelve free, read-only tools an AI assistant can run: Microsoft 365 costs and deadlines, SQL Server connection fixes, T-SQL review, MSP pricing, and more. No account and no key.

**Server address:** `https://mcp.tekautomations.com/mcp` (Streamable HTTP)

Try it in the browser first: [tekautomations.com/ai-tools](https://tekautomations.com/ai-tools/?utm_source=github)

![A license cost answer with inputs you can change](docs/card.png)

## Connect

Claude Code:

```
claude mcp add --transport http tekautomations https://mcp.tekautomations.com/mcp
```

In any other app that takes a remote MCP server, paste the address and choose no sign-in.

Then ask: "We have 60 Business Premium licenses and 11 are unused. What is that costing us?"

## Tools

| Tool | What it answers |
| --- | --- |
| `microsoft_365_license_cost` | What the licenses cost, and what the unused ones waste |
| `microsoft_365_copilot_cost` | The cheapest way to add Copilot, and when current offers end |
| `msp_price_per_user` | What a managed service provider should charge to hit a margin |
| `compare_n8n_make_zapier` | Which automation platform is cheapest at your volume |
| `power_automate_license_cost` | The cheapest valid license mix |
| `automation_payback` | How long an automation takes to pay for itself |
| `microsoft_365_deadlines` | What Microsoft turns off next, what breaks, and the source |
| `sql_connection_string` | A .NET connection string for SQL Server or Azure SQL, with placeholders |
| `sql_connection_error` | What a connection error means and how to fix it |
| `tsql_review_checklist` | What to look for in a trigger or stored procedure |
| `automation_recipe` | One automation idea, in a home version and a work version |
| `find_automation_guide` | Step-by-step guides on tekautomations.com |

Prices are US list prices in USD. Each cost answer says when they were checked.

## What it keeps

- Daily totals of which tool ran. Not the inputs, the question or an IP address.
- For rate limiting, a hash of the caller's address with a key that is replaced every minute.
- No tool has a field for passwords, server names, code or user lists. The T-SQL tool returns a checklist, and the assistant reads the code itself.

## Run it yourself

Needs PHP 8.1 or newer. The smoke test needs Node 18 or newer.

```
php -S 127.0.0.1:8080 router.php
node test/smoke.mjs
```

`mcp.php` is the whole server. `mcp-data.json` holds the prices, dates and text, and is generated from the source of tekautomations.com, so edits to it here don't change the live server. `mcp-card.html` is the card some chat apps show.

## Contact

Found a wrong price or date? Open an issue or write to hello@tekautomations.com.

Not affiliated with Microsoft, Google, Wyze, n8n, Make or Zapier.

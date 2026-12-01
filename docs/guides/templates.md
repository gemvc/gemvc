# Customizing CLI Codegen Templates

**Related:** [cli.md](cli.md) · [cli-reference.md](cli-reference.md) · [github.com/gemvc/cli-dev](https://github.com/gemvc/cli-dev)

Code generation (`gemvc create:crud|service|controller|model|table`) is provided by **`gemvc/cli-dev`** (`composer require --dev gemvc/cli-dev`).

---

## Template Resolution Order

When a `create:*` command runs, `gemvc/cli-base` (`AbstractBaseGenerator`) resolves templates in order:

1. `{project}/templates/cli/<name>.template` (project override — takes precedence)
2. `vendor/gemvc/cli-dev/templates/cli/<name>.template` (package default fallback)

## Available Templates

| File | Generates |
|---|---|
| `service.template` | `app/api/{Name}.php` |
| `controller.template` | `app/controller/{Name}Controller.php` |
| `model.template` | `app/model/{Name}Model.php` |
| `table.template` | `app/table/{Name}Table.php` |

## How to Customize

Copy only the templates you want to override from `vendor/gemvc/cli-dev/templates/cli/` into `{project}/templates/cli/`:

```bash
mkdir -p templates/cli
cp vendor/gemvc/cli-dev/templates/cli/*.template templates/cli/
```

Commit `templates/cli/` to your project's git repository so every team member generates identical boilerplate.

## Template Variables

| Placeholder | Replaced with | Example (`Product`) |
|---|---|---|
| `{$serviceName}` | StudlyCase service name | `Product` |
| `{$serviceNameLower}` | lowercase name | `product` |
| `{$tableName}` | snake_case plural table name | `products` |

## Troubleshooting

- **`create:*` command not found:** install `composer require --dev gemvc/cli-dev`.
- **Template not found:** ensure `gemvc/cli-dev` is installed or that `{project}/templates/cli/<name>.template` exists.
- **Unreplaced placeholder:** verify exact brace syntax (`{$serviceName}`, not `{{serviceName}}`).

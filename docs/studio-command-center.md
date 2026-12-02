# Zara Studio command center

Studio includes a controlled command center at `/studio/commands`. It lets an authenticated developer run a small, explicit allowlist of Zara Console commands without leaving the native Zara development tool.

## Available commands

| Command | Effect | Confirmation |
| --- | --- | --- |
| `about` | Displays Zara, PHP, project path, and routing environment information. | No; read-only. |
| `route:list` | Lists routes currently registered by the project. | No; read-only. |
| `route:clear` | Clears the compiled route cache; Zara can rebuild it on the next request. | Required. |
| `studio:cache-clear` | Clears compiled Studio views and Studio schema snapshots under project storage. | Required. |

The list is deliberately maintained in `StudioCommandRunner`. Other Console commands—including migrations, code generation, container operations, and arbitrary shell programs—are not exposed by the web interface. Studio does not accept command-line arguments or options from the request.

## Security and output

- Studio routes exist only in a development environment and remain behind the separate Studio login gate.
- Every command submission is a POST protected by the framework CSRF token.
- Cache-changing actions require an explicit confirmation checkbox, and the runner independently refuses them without confirmation.
- The runner instantiates only the listed Zara command classes; it does not invoke a process, shell, or user-provided command string.
- Command output is captured, capped at 32 KiB, HTML-escaped in the page, and responses use private no-store headers.
- Unexpected execution errors are replaced with a generic message instead of exposing an exception trace or configuration secret.

This command center complements, rather than replaces, the CLI. Add a command to the allowlist only after reviewing its side effects, dependencies, arguments, execution time, and output. Commands that modify schema/data, generate files, require interactive input, or can execute arbitrary project code should not be added without a separate design and explicit safeguards.

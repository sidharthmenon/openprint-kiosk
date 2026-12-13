---
name: laravel-readability
description: Enforces clean, idiomatic, and readable Laravel PHP code. Trigger automatically when writing, reviewing, or refactoring PHP files, controllers, actions, models, or Livewire components.
---

# Laravel Readability & Clean Code Standards

When writing or refactoring Laravel PHP code, prioritize clarity, consistency with the existing codebase, and idiomatic framework features over clever abstractions.

## 1. Consistency First
- Inspect adjacent files in the same directory before writing code. Match existing naming conventions, folder structures, and PHP version syntax.

## 2. PHP 8.3+ Type Safety & Structure
- Add `declare(strict_types=1);` at the top of new PHP files.
- Always specify explicit parameter types and return types (including `: void`, `: View`, and `: RedirectResponse`).
- Use constructor property promotion and `readonly` properties for immutable classes (such as Actions, DTOs, and Services).
- Avoid redundant docblocks that merely repeat native type hints. Only add PHPDoc when specifying array shapes or generics (e.g., `@return Collection<int, User>`).

## 3. Control Flow & Method Design
- **Use Early Returns:** Invert `if` conditions and return early to eliminate deep nesting and unnecessary `else` blocks.
- **Keep Controllers Thin:** Delegate validation to `FormRequest` classes and multi-step business logic to single-purpose `Action` classes (e.g., `CreateOrderAction`).
- **Use `match` Over `switch`:** Prefer strict `match` expressions for clean conditional value mapping.

## 4. Idiomatic Laravel Conventions
- Prefer fluent Laravel helpers and Collections (`->when()`, `->map()`, `->firstOrFail()`) over verbose `foreach` loops with temporary arrays.
- Use array syntax for validation rules (`['required', 'string', Rule::unique('users')->ignore($this->user)]`) instead of pipe-delimited strings.
- Prefer `casts()` methods on Eloquent models over the legacy `$casts` property array (Laravel 11+).
- Never use raw `env()` calls outside of `config/*.php` files; always read via `config()`.
- imports class with `use` instead of writing full class names inline

## 5. File Size & Complexity Limits
- **Maximum lines per file:** Keep PHP classes under **250 lines** and methods under **25 lines**.
- **No monolithic files:** Never put multiple classes, unrelated helper functions, or mixed concerns into a single file.
- **Early extraction:** If a file approaches the line limit or handles more than one distinct responsibility, split it into dedicated classes immediately.

## 6. Strict Layer Separation
- **Controllers (`app/Http/Controllers/`):** Keep controllers thin. Only validate input, call a single Action or Service, and return a Response or Resource.
- **Validation (`app/Http/Requests/`):** Always extract validation rules and authorization checks into dedicated Form Request classes.
- **Business Logic (`app/Actions/` or `app/Services/`):** Place multi-step workflows in single-purpose invokable Action classes (e.g., `CreateOrderAction`).
- **Data Transfer (`app/DTOs/`):** Pass structured data between layers using `readonly` DTO classes instead of large associative arrays.
- **Models (`app/Models/`):** Restrict Eloquent models to relationships, casts, scopes, and accessors. Move complex queries to custom Query Builders (`app/Builders/`) and side effects to Observers or Listeners.
- **API Formatting (`app/Http/Resources/`):** Never transform models inline inside controllers; always use Eloquent API Resources.

## 7. Refactoring Rule
- Before adding new methods to an existing file over 200 lines, propose and execute a split into smaller, cohesive classes first.

## 8. Verification Step
- After editing PHP files, run `./vendor/bin/pint --dirty` (if Laravel Pint is installed) to ensure formatting aligns with project style rules.

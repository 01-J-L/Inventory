<?php

declare(strict_types=1);

namespace App\Core;

use App\Exceptions\HttpException;
use App\Exceptions\ValidationException;

/**
 * Base class for every controller.
 *
 * Controllers stay thin: validate input, call a Service, return a Response.
 * They never contain SQL and never call other controllers.
 */
abstract class Controller
{
    /** @param array<string, mixed> $data */
    protected function view(string $template, array $data = [], int $status = 200, ?string $layout = 'layouts/app'): Response
    {
        return Response::html(View::render($template, $data, $layout), $status);
    }

    protected function json(mixed $data, int $status = 200): Response
    {
        return Response::json($data, $status);
    }

    /** @param array<string, string|int> $params */
    protected function redirectTo(string $routeName, array $params = []): Response
    {
        return Response::redirect(route($routeName, $params));
    }

    protected function back(Request $request, string $fallbackRoute = 'home'): Response
    {
        return Response::redirect($request->back(route($fallbackRoute)));
    }

    /**
     * Validates or throws ValidationException (handled centrally: redirect back
     * with errors for forms, 422 JSON for API calls).
     *
     * @param array<string, string|list<string>> $rules
     * @param array<string, string> $labels
     * @return array<string, mixed> only the validated fields
     */
    protected function validate(Request $request, array $rules, array $labels = []): array
    {
        $validator = Validator::make($request->all(), $rules, $labels);
        if ($validator->fails()) {
            $old = $request->all();
            unset($old['password'], $old['password_confirmation'], $old[Csrf::FIELD]);
            throw new ValidationException($validator->errors(), $old);
        }
        return $validator->validated();
    }

    /** Shows a one-time message on the next page. Types: success, info, warning, danger. */
    protected function flash(string $type, string $message): void
    {
        Session::flash('message', ['type' => $type, 'text' => $message]);
    }

    protected function abort(int $status, string $message = ''): never
    {
        throw new HttpException($status, $message);
    }

    /** Id of the signed-in user (the route's 'auth' middleware guarantees one). */
    protected function actorId(): int
    {
        return (int) requireLogin()['id'];
    }

    /**
     * Runs a business action. Field errors (ValidationException) and business
     * rule refusals (DomainException) both send the user back to the form
     * they came from (same-site Referer, else $fallbackRoute) with input kept.
     */
    protected function attempt(Request $request, callable $action, string $fallbackRoute, array $fallbackParams = []): Response
    {
        $backTo = $request->back(route($fallbackRoute, $fallbackParams));
        try {
            return $action();
        } catch (ValidationException $e) {
            if ($request->wantsJson()) {
                throw $e;
            }
            Session::flash('errors', $e->errors());
            Session::flash('old', $e->oldInput());
            return Response::redirect($backTo);
        } catch (\DomainException $e) {
            $this->flash('danger', $e->getMessage());
            $old = $request->all();
            unset($old[Csrf::FIELD]);
            Session::flash('old', $old);
            return Response::redirect($backTo);
        }
    }

    /** Request query values as strings, limited to the given keys (for filters). @return array<string, string> */
    protected function filters(Request $request, array $keys): array
    {
        $out = [];
        foreach ($keys as $k) {
            $v = $request->query($k);
            if (is_string($v) && trim($v) !== '') {
                $out[$k] = mb_substr(trim($v), 0, 100);
            }
        }
        return $out;
    }

    protected function page(Request $request): int
    {
        $p = $request->query('page');
        return is_string($p) && ctype_digit($p) ? max(1, (int) $p) : 1;
    }
}

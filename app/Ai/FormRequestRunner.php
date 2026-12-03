<?php

namespace App\Ai;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\Route;
use Illuminate\Validation\ValidationException;

/**
 * Runs one of the app's own form requests (authorisation, clean-up and
 * validation, including its "after" checks) on data the assistant collected,
 * exactly as if the form had been submitted. Nothing is duplicated.
 */
final class FormRequestRunner
{
    /**
     * @template T of FormRequest
     *
     * @param  class-string<T>  $class
     * @param  array<string, mixed>  $routeParameters  e.g. ['dispatch' => $dispatch]
     * @return T the validated request
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public static function run(string $class, array $data, User $user, array $routeParameters = []): FormRequest
    {
        /** @var FormRequest $request */
        $request = $class::create('/ai-assistant', 'POST', $data);
        $request->setContainer(app())->setRedirector(app(Redirector::class));
        $request->setUserResolver(fn () => $user);

        $route = new Route(['POST'], 'ai-assistant', fn () => null);
        $route->bind($request);
        foreach ($routeParameters as $name => $value) {
            $route->setParameter($name, $value);
        }
        $request->setRouteResolver(fn () => $route);

        $request->validateResolved();

        return $request;
    }
}

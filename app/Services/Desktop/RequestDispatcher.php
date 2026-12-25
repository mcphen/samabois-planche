<?php

namespace App\Services\Desktop;

use App\Http\Middleware\CheckRole;
use App\Http\Middleware\LogUserActivity;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\UserActivityLog;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Exécute une route /admin/* du site pour le compte d'une application desktop.
 *
 * Le contrôle des rôles de la route est conservé ; seuls session et CSRF, sans objet
 * avec un jeton Sanctum, sont écartés. Une opération portant un `op_id` n'est appliquée
 * qu'une fois, même si l'application la renvoie après une coupure réseau.
 */
class RequestDispatcher
{
    /** Actions du site qui n'ont pas de sens depuis une application desktop. */
    private const FORBIDDEN = ['admin/dashboard/sync'];

    /** @var array<int, array{0: string, 1: int}> */
    private array $created = [];

    public function __construct(private Router $router)
    {
    }

    public function handle(User $user, string $method, string $path, array $data, array $files, ?string $opId): array
    {
        if ($method === 'GET' || $opId === null) {
            return $this->normalize($this->dispatch($user, $method, $path, $data, $files));
        }

        if ($stored = $this->findOperation($opId, $user)) {
            return $stored;
        }

        DB::beginTransaction();

        try {
            // La clé unique bloque un éventuel envoi simultané de la même opération
            DB::table('desktop_operations')->insert([
                'op_id'      => $opId,
                'user_id'    => $user->id,
                'method'     => $method,
                'path'       => Str::limit($path, 250, ''),
                'status'     => 0,
                'created_at' => now(),
            ]);

            $result = $this->normalize($this->dispatch($user, $method, $path, $data, $files));

            if ($result['status'] >= 400) {
                DB::rollBack();
                $result['created'] = [];

                // Une erreur serveur peut être passagère : l'application réessaiera
                if ($result['status'] < 500) {
                    DB::table('desktop_operations')->insertOrIgnore([
                        'op_id'      => $opId,
                        'user_id'    => $user->id,
                        'method'     => $method,
                        'path'       => Str::limit($path, 250, ''),
                        'status'     => $result['status'],
                        'result'     => json_encode($result),
                        'created_at' => now(),
                    ]);
                }

                return $result;
            }

            DB::table('desktop_operations')->where('op_id', $opId)->update([
                'status' => $result['status'],
                'result' => json_encode($result),
            ]);
            DB::commit();

            return $result;
        } catch (Throwable $e) {
            DB::rollBack();

            if ($stored = $this->findOperation($opId, $user)) {
                return $stored;
            }

            throw $e;
        }
    }

    private function findOperation(string $opId, User $user): ?array
    {
        $operation = DB::table('desktop_operations')->where('op_id', $opId)->first();

        if (! $operation) {
            return null;
        }

        abort_if((int) $operation->user_id !== (int) $user->id, 403, 'Opération appartenant à un autre utilisateur.');

        return $operation->result ? json_decode($operation->result, true) : null;
    }

    private function dispatch(User $user, string $method, string $path, array $data, array $files): Response
    {
        $outer = request();
        $temp  = [];
        $sub   = Request::create(
            $path,
            $method,
            $data,
            [],
            $this->uploadedFiles($files, $temp),
            [
                'HTTP_ACCEPT'     => 'application/json',
                'HTTP_X_INERTIA'  => 'true',
                'HTTP_USER_AGENT' => (string) $outer->userAgent(),
                'REMOTE_ADDR'     => $outer->ip(),
                'HTTP_HOST'       => $outer->getHttpHost(),
                'HTTPS'           => $outer->isSecure() ? 'on' : 'off',
            ]
        );
        $sub->setUserResolver(fn () => $user);

        $this->created = [];
        Event::listen('eloquent.created: *', function (string $event, array $payload) {
            $model = $payload[0];

            if (! $model instanceof AuditLog && ! $model instanceof UserActivityLog) {
                $this->created[] = [$model->getTable(), (int) $model->getKey()];
            }
        });

        app()->instance('request', $sub);

        try {
            $route = $this->router->getRoutes()->match($sub);
            abort_if(! str_starts_with($route->uri(), 'admin/') || in_array($route->uri(), self::FORBIDDEN, true), 404);

            $sub->setRouteResolver(fn () => $route);
            $route->setContainer(app());

            $middleware = collect($this->router->gatherRouteMiddleware($route))
                ->filter(fn ($m) => is_string($m) && str_starts_with($m, CheckRole::class))
                ->prepend(SubstituteBindings::class)
                ->when($method !== 'GET', fn ($m) => $m->prepend(LogUserActivity::class))
                ->values()
                ->all();

            return (new Pipeline(app()))
                ->send($sub)
                ->through($middleware)
                ->then(fn ($request) => $this->router->prepareResponse($request, $route->run()));
        } catch (Throwable $e) {
            $handler = app(ExceptionHandler::class);
            $handler->report($e);

            return $handler->render($sub, $e);
        } finally {
            app()->instance('request', $outer);
            Event::forget('eloquent.created: *');
            array_map(fn ($file) => @unlink($file), $temp);
        }
    }

    private function normalize(Response $response): array
    {
        $result = ['status' => $response->getStatusCode(), 'body' => null, 'created' => $this->created];

        if ($response->isRedirection()) {
            $target = parse_url((string) $response->headers->get('Location'));

            return [...$result, 'location' => ($target['path'] ?? '/') . (isset($target['query']) ? '?' . $target['query'] : '')];
        }

        if ($response instanceof JsonResponse) {
            return [...$result, 'body' => $response->getData(true)];
        }

        if ($response->isSuccessful()) {
            return [...$result, 'binary' => $response];
        }

        return [...$result, 'body' => ['message' => 'Erreur serveur (' . $response->getStatusCode() . ').']];
    }

    /**
     * @param  array<string, array{name: string, content: string}>  $files  Contenu en base64
     * @param  array<int, string>  $temp
     */
    private function uploadedFiles(array $files, array &$temp): array
    {
        return collect($files)->map(function (array $file) use (&$temp) {
            $path = tempnam(sys_get_temp_dir(), 'dsk');
            file_put_contents($path, base64_decode((string) ($file['content'] ?? ''), true) ?: '');
            $temp[] = $path;

            return new UploadedFile($path, basename((string) ($file['name'] ?? 'fichier')), null, null, true);
        })->all();
    }
}

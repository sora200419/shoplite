<?php

namespace App\OpenApi;

use App\Support\ErrorCode;
use App\Support\IdempotencyKey;
use Dedoc\Scramble\Extensions\OperationExtension;
use Dedoc\Scramble\Support\Generator\Header;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\SecurityRequirement;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Dedoc\Scramble\Support\Generator\Types\ArrayType;
use Dedoc\Scramble\Support\Generator\Types\IntegerType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\RouteInfo;
use Dedoc\Scramble\Support\Type\ObjectType as PhpObject;
use Illuminate\Support\Str;
use ReflectionAttribute;
use ReflectionEnumBackedCase;

/**
 * Adds to every operation of the API docs what Scramble cannot infer: this app's error envelope
 * and error codes, the session cookie, the CSRF header and the Idempotency-Key header. Registered
 * in config/scramble.php; checked by tests/Feature/ApiDocsTest.php.
 */
final class DescribeOperation extends OperationExtension
{
    private const SESSION = 'session';

    public function handle(Operation $operation, RouteInfo $routeInfo): void
    {
        $middleware = collect($routeInfo->route->gatherMiddleware())->filter(fn ($name): bool => is_string($name));
        $has = fn (string $prefix): bool => $middleware->contains(fn (string $name): bool => Str::startsWith($name, $prefix));

        $needsLogin = $has('auth:');
        $writes = ! in_array($operation->method, ['get', 'head'], true);

        [$answers, $inferredErrors] = $this->splitResponses($operation);

        /** @var array<int, list<ErrorCode>> $errors */
        $errors = [];
        foreach ($this->declared($routeInfo) as $fails) {
            $errors[$fails->status][] = $fails->code;
        }
        if ($needsLogin) {
            $errors[401][] = ErrorCode::Unauthenticated;
        }
        if ($has('can:')) {
            $errors[403][] = ErrorCode::Forbidden;
        }
        if (in_array(404, $inferredErrors, true)) {
            $errors[404][] = ErrorCode::NotFound;
        }
        if ($writes) {
            $errors[419][] = ErrorCode::CsrfTokenMismatch;
        }
        if (in_array(422, $inferredErrors, true)) {
            $errors[422][] = ErrorCode::ValidationFailed;
        }
        if ($has('throttle:')) {
            $errors[429][] = ErrorCode::TooManyAttempts;
        }
        ksort($errors);

        $operation->responses = $answers;
        foreach ($errors as $status => $codes) {
            $operation->addResponse($this->errorResponse($status, $codes));
        }

        $operation->security = [];
        if ($needsLogin) {
            $this->openApiTransformer->getComponents()->addSecurityScheme(self::SESSION, $this->sessionCookie());
            $operation->addSecurity(new SecurityRequirement([self::SESSION => []]));
        }
        if ($writes) {
            $operation->addParameters([$this->csrfHeader()]);
        }
        if (in_array(ErrorCode::IdempotencyKeyRequired, $errors[400] ?? [], true)) {
            $operation->addParameters([$this->idempotencyKeyHeader()]);
        }
    }

    /**
     * Scramble's own error responses describe Laravel's default JSON, which this API never sends,
     * so only their status codes are used.
     *
     * @return array{0: list<Response|Reference>, 1: list<int>} successful answers, error statuses
     */
    private function splitResponses(Operation $operation): array
    {
        $answers = [];
        $errors = [];
        foreach ($operation->responses ?? [] as $response) {
            $code = (int) ($response instanceof Reference ? $response->resolve() : $response)->code;
            if ($code >= 400) {
                $errors[] = $code;
            } else {
                $answers[] = $response;
            }
        }

        return [$answers, $errors];
    }

    /** @return list<Fails> */
    private function declared(RouteInfo $routeInfo): array
    {
        return array_map(
            fn (ReflectionAttribute $attribute): Fails => $attribute->newInstance(),
            $routeInfo->reflectionMethod()?->getAttributes(Fails::class) ?? [],
        );
    }

    /** @param  list<ErrorCode>  $codes */
    private function errorResponse(int $status, array $codes): Response
    {
        $response = Response::make($status)
            ->setDescription(implode("\n\n", array_map(
                fn (ErrorCode $code): string => "`{$code->value}`: ".$this->meaning($code),
                $codes,
            )))
            ->setContent('application/json', $this->envelope());
        // The same list for programs.
        $response->setExtensionProperty('error-codes', array_map(fn (ErrorCode $code): string => $code->value, $codes));

        if ($status === 429) {
            $response->addHeader('Retry-After', new Header(
                description: 'Seconds to wait before trying again.',
                required: true,
                schema: Schema::fromType(new IntegerType),
            ));
        }

        return $response;
    }

    /** The comment on the enum case, without its leading status ("409: "). */
    private function meaning(ErrorCode $code): string
    {
        $comment = (string) (new ReflectionEnumBackedCase($code, $code->name))->getDocComment();
        $text = Str::squish((string) preg_replace('#^\s*/?\*+/?|\*/\s*$#m', ' ', $comment));

        return (string) preg_replace('/^\d{3}: /', '', $text);
    }

    /** #/components/schemas/ApiError, the one error shape (App\Support\ApiError). */
    private function envelope(): Reference
    {
        $components = $this->openApiTransformer->getComponents();
        if (! $components->hasSchema('ApiError')) {
            $fields = (new ObjectType)->additionalProperties((new ArrayType)->setItems(new StringType));
            $fields->setDescription('Messages per input field; only sent when the error belongs to fields.');

            $error = (new ObjectType)
                ->addProperty('code', $this->openApiTransformer->transform(new PhpObject(ErrorCode::class)))
                ->addProperty('message', (new StringType)->setDescription('For people; may change. Programs should use `code`.'))
                ->addProperty('fields', $fields)
                ->setRequired(['code', 'message']);

            $components->addSchema('ApiError', Schema::fromType(
                (new ObjectType)->addProperty('error', $error)->setRequired(['error']),
            ));
        }

        return $components->getSchemaReference('ApiError');
    }

    private function sessionCookie(): SecurityScheme
    {
        return SecurityScheme::apiKey('cookie', (string) config('session.cookie'))
            ->setDescription('The session cookie that `POST /login` and `POST /register` set (HttpOnly; browsers send it by themselves).');
    }

    private function csrfHeader(): Parameter
    {
        return Parameter::make('X-XSRF-TOKEN', 'header')
            ->required(true)
            ->description('The URL-decoded value of the `XSRF-TOKEN` cookie, which `GET /sanctum/csrf-cookie` sets. Missing or wrong: 419 `CSRF_TOKEN_MISMATCH`.')
            ->setSchema(Schema::fromType(new StringType));
    }

    private function idempotencyKeyHeader(): Parameter
    {
        // The same rule as App\Support\IdempotencyKey, in JSON Schema's regex dialect.
        $pattern = str_replace('\z', '$', trim(IdempotencyKey::PATTERN, '/'));

        return Parameter::make('Idempotency-Key', 'header')
            ->required(true)
            ->description('A new value (such as a UUID) for each order or payment. Sending the same value again, also at the same moment, never does it twice: the answer is the first result, with `Idempotent-Replayed: true`.')
            ->setSchema(Schema::fromType((new StringType)->pattern($pattern)));
    }
}

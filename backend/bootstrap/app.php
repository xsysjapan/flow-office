<?php

use App\Domain\EventSourcing\BulkOperationRejected;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Integration\Exceptions\OAuthClientBlockedException;
use App\Domain\Leave\Exceptions\LeaveApprovalRequiredException;
use App\Http\Middleware\ApplyOperationContextFromAuth;
use App\Http\Middleware\BlockDuringReadModelRebuild;
use App\Http\Middleware\CheckAbilitiesOrFullSession;
use App\Http\Middleware\CheckForAnyAbilityOrFullSession;
use App\Http\Middleware\EnsureActiveAccount;
use App\Http\Middleware\EnsureIntegrationEnabled;
use App\Http\Middleware\EnsureEffectiveFeature;
use App\Http\Middleware\EnsureEffectivePermission;
use App\Http\Middleware\EnsureFullAccessOrExplicitAbility;
use App\Http\Middleware\EnsureRouteFeatureAccess;
use App\Http\Middleware\SetOperationContext;
use Dotenv\Dotenv;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

// withRouting()のapiPrefixはこのファイルの実行時(Laravel標準の.env読み込み
// ブートストラッパーより前)に評価されるため、通常のenv()では.envの値を参照できない
// (configキャッシュの有無に関わらず常に既定値にフォールバックしてしまう)。
// そのため明示的に先読みする。
if (file_exists(dirname(__DIR__).'/.env')) {
    Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
}

// config('app.api_prefix')が空文字の環境では'prefix/*'が'/*'になり、
// 先頭スラッシュなしのリクエストパスに常にマッチしなくなるため、空の場合は'*'にする。
// クロージャとして定義する(トップレベル関数だとLaravelのテストが各テストごとに
// このファイルをrequireし直すため、2件目以降のテストで関数の再宣言エラーになる)。
$isApiRequest = function (Request $request): bool {
    $apiPrefix = config('app.api_prefix', '');

    return $request->is($apiPrefix === '' ? '*' : $apiPrefix.'/*');
};

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: env('APP_API_PREFIX', ''),
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) use ($isApiRequest): void {
        $middleware->alias([
            'feature' => EnsureEffectiveFeature::class,
            'permission' => EnsureEffectivePermission::class,
            'feature.route' => EnsureRouteFeatureAccess::class,
            'account.active' => EnsureActiveAccount::class,
            'integration.enabled' => EnsureIntegrationEnabled::class,
            // 端末(devices)・認証キー発行トークン等、限定abilityのSanctumトークン用。
            // docs/23-usecases-devices.md UC-D002参照。Sanctum標準のCheckAbilities/
            // CheckForAnyAbilityではなく、解決可能なトークンが無い場合(通常のログイン
            // セッション・テストのactingAs())をフルアクセスとして扱う版を使う
            // (CheckForAnyAbilityOrFullSession参照)。
            'abilities' => CheckAbilitiesOrFullSession::class,
            'ability' => CheckForAnyAbilityOrFullSession::class,
        ]);

        // 限定abilityのトークンが、それ用に用意された経路(ability:/abilities:が
        // 明示的に付与されたルート)以外の一般APIを操作できないようにするグローバルな
        // 安全策(docs/23-usecases-devices.md UC-D002「重要な考慮事項」)。
        $middleware->api(append: [EnsureFullAccessOrExplicitAbility::class]);

        // ReadModelの作り直しの実行中は全APIを503(メンテナンス中)にする。認証より前に判定する。
        $middleware->api(prepend: [BlockDuringReadModelRebuild::class]);

        // 操作の入力元(文脈)。認証より前に既定のwebで初期化し、認証後に連携・端末へ精緻化する。
        // どちらもterminateでクリアする(docs/03-architecture.md・原則9の入力元の記録)。
        $middleware->api(prepend: [SetOperationContext::class]);
        $middleware->api(append: [ApplyOperationContextFromAuth::class]);

        $middleware->redirectGuestsTo(
            fn (Request $request) => $isApiRequest($request) ? null : route('login'),
        );
    })
    ->withExceptions(function (Exceptions $exceptions) use ($isApiRequest): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $isApiRequest($request));

        // CommandHandlerが検知した業務ルール違反はクライアント起因のエラーとして422で返す。
        // 承認が必要な休暇の直接申請の拒否には error_code を付ける(MCPが文言に依存せず判断する)。DomainRuleExceptionより前に登録する(先に一致したものが使われる)。
        $exceptions->render(function (LeaveApprovalRequiredException $e, Request $request) use ($isApiRequest) {
            if ($isApiRequest($request)) {
                return response()->json(['message' => $e->getMessage(), 'error_code' => LeaveApprovalRequiredException::ERROR_CODE], 422);
            }
        });

        // ブロック中のOAuth2クライアントの新しい許可の拒否にも error_code(client_blocked)を付ける(既存連携の呼び出しの403と同じ理由コード)。
        $exceptions->render(function (OAuthClientBlockedException $e, Request $request) use ($isApiRequest) {
            if ($isApiRequest($request)) {
                return response()->json(['message' => $e->getMessage(), 'error_code' => OAuthClientBlockedException::ERROR_CODE], 422);
            }
        });

        $exceptions->render(function (DomainRuleException $e, Request $request) use ($isApiRequest) {
            if ($isApiRequest($request)) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        });

        // 一括操作の全部か無しか: 失敗した対象と理由の一覧を422で返す(入力検証の422とはcodeで見分ける)。
        $exceptions->render(function (BulkOperationRejected $e, Request $request) use ($isApiRequest) {
            if ($isApiRequest($request)) {
                return response()->json($e->toResponseBody(), 422);
            }
        });

    })->create();

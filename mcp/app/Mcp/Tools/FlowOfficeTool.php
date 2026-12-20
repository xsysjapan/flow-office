<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Support\BackendApiException;
use App\Mcp\Support\BackendSession;
use App\Mcp\Support\ToolFailure;
use App\Models\McpAuditLog;
use App\Models\McpUser;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Throwable;

/**
 * flow-officeの全MCPツールの基底。mcp/は勤怠計算ロジックを持たず、各ツールはbackend APIを呼ぶだけ
 * (設計原則9・11)。ここで全ツールに共通して次を担保する。
 *
 * 1. backendの個人連携トークンを、認証ユーザー×現在のOAuthクライアントの組から解決する(BackendSession)。
 * 2. requiredScopes() を、backend `/access/me` の token_scopes(連携トークンのability。スコープの正)と照合する
 *    (shouldRegisterで一覧・ToolSearchの検索・実行から外し、実行時にも拒否する)。
 * 3. backend `/access/me` のFeature/Permissionを、requiredScopesについて毎回再確認する(hasEffectiveAccess)。
 * 4. backendが401/403を返したら、そのユーザー×クライアントのPassportトークンを失効し、レスポンスを401にする。
 * 5. 監査ログ(mcp_audit_logs。トークン・入力値の本文は保存しない)を記録する。
 */
abstract class FlowOfficeTool extends Tool
{
    /**
     * backendスコープ(docs/25 UC-I002)。
     *
     * @return string[]
     */
    abstract public function requiredScopes(): array;

    /**
     * 入力のバリデーションルール(型・必須。詳細な業務検証はbackend側)。
     *
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        return [];
    }

    /**
     * バリデーションのエラーメッセージ(属性別。既定はLaravelの標準文言)。
     *
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [];
    }

    /**
     * バリデーションの前に入力を正規化する(例: 空文字を null にする)。既定は何もしない。
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    protected function normalizeInput(array $input): array
    {
        return $input;
    }

    /**
     * ツール本体。成功時の戻り値はJSONとして返す。失敗は例外(BackendApiException等)で表す。
     */
    abstract protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed;

    /**
     * tools/list の応答を小さく保つため、クラス名由来の既定のtitle(name・descriptionと重複する)を外し、
     * 空のinputSchema.propertiesをJSONのオブジェクト({})にする(空配列のまま出すと[]になり、
     * JSON Schemaとして不正になる)。
     */
    public function toArray(): array
    {
        $tool = parent::toArray();

        unset($tool['title'], $tool['annotations']['title']);

        if (($tool['inputSchema']['properties'] ?? null) === []) {
            $tool['inputSchema']['properties'] = (object) [];
        }

        return $tool;
    }

    /**
     * ツール一覧に出すかどうか。backendの状態(`/access/me`)を確認できないとき(取得失敗・token_scopes欠落・
     * ["*"])は安全側で出さない。縮小したスコープ・Feature・Permissionで使えないツールも出さない。
     */
    public function shouldRegister(BackendSession $session): bool
    {
        if ($session->user() === null || $session->link() === null) {
            return false;
        }

        $access = $session->access();
        if ($session->revokeIfBackendRejected()) {
            return false;
        }

        $tokenScopes = $session->tokenScopes();
        if ($access === null || $tokenScopes === null) {
            return false;
        }

        return array_diff($this->requiredScopes(), $tokenScopes) === []
            && $session->hasEffectiveAccess($this->requiredScopes(), $access);
    }

    public function handle(Request $request, BackendSession $session): Response
    {
        $result = McpAuditLog::RESULT_SUCCESS;

        try {
            $user = $session->user();
            $client = $session->client();
            if ($user === null || $client === null) {
                $result = McpAuditLog::RESULT_FORBIDDEN;

                return Response::error('flow-officeとの連携が見つかりません。AIクライアントから接続をやり直してください。');
            }

            $access = $session->access();
            if ($access === null) {
                $result = $session->authFailureStatus() !== null ? McpAuditLog::RESULT_FORBIDDEN : McpAuditLog::RESULT_BACKEND_ERROR;

                return Response::error('flow-office APIに接続できないか、連携が無効です。');
            }

            $tokenScopes = $session->tokenScopes();
            if ($tokenScopes === null) {
                $result = McpAuditLog::RESULT_BACKEND_ERROR;

                return Response::error('flow-officeでこの連携の許可範囲を一時的に確認できません。時間をおいて再試行してください。');
            }

            $missing = array_diff($this->requiredScopes(), $tokenScopes);
            if ($missing !== []) {
                $result = McpAuditLog::RESULT_FORBIDDEN;

                return Response::error('この連携では許可されていない操作です。必要な許可: '.implode(', ', $missing));
            }

            if (! $session->hasEffectiveAccess($this->requiredScopes(), $access)) {
                $result = McpAuditLog::RESULT_FORBIDDEN;

                return Response::error('現在のFeatureまたはPermissionではこのツールを利用できません。');
            }

            $request->merge($this->normalizeInput($request->all()));
            $request->validate($this->rules(), $this->messages());

            return Response::text(
                json_encode($this->run($request, $client, $user), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
            );
        } catch (ValidationException $e) {
            $result = McpAuditLog::RESULT_INVALID_INPUT;

            throw $e;
        } catch (BackendApiException $e) {
            $result = in_array($e->status, [401, 403], true) ? McpAuditLog::RESULT_FORBIDDEN : McpAuditLog::RESULT_BACKEND_ERROR;

            return Response::error("flow-office APIエラー(HTTP {$e->status}): {$e->getMessage()}");
        } catch (ToolFailure $e) {
            $result = McpAuditLog::RESULT_INVALID_INPUT;

            return Response::error($e->getMessage());
        } catch (Throwable $e) {
            $result = McpAuditLog::RESULT_INVALID_INPUT;

            return Response::error('予期しないエラーが発生しました: '.$e->getMessage());
        } finally {
            $session->audit($this->name(), $result);
            $session->revokeIfBackendRejected();
        }
    }
}

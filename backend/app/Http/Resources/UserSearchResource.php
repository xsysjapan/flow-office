<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * UserResourceの軽量版。承認者選択(UserPicker)など、一般社員も含め誰でも使える
 * 検索エンドポイント(UserController::search)専用。入社日・退社日・雇用区分・ロールは
 * 含めない(それらはuser.view Permissionで保護されたUserResourceでのみ返す)。
 *
 * メールアドレスは`*`能力のトークン(Webのログイン)とトークンを介さない認証でだけ返す。
 * 承認者候補の検索(approver:search)だけを持つ限定トークン(AI連携)には返さない
 * (社員名簿の引き出しを防ぐ。20261220-approver-search-hardening)。
 */
class UserSearchResource extends JsonResource
{
    /**
     * 現在のリクエストが承認者候補の検索の限定トークン(`*`能力を持たないSanctumトークン)か。
     * 検索の絞り込み(UserController::search)と応答のemail省略(toArray)はこの判定を共有する。
     * トークンを解決できない場合(セッション認証・テストのactingAs())はフルアクセスとして扱う
     * (Controller::currentTokenHasFullAccessと同じ判定)。
     */
    public static function isLimitedApproverSearch(Request $request): bool
    {
        $token = $request->user()?->currentAccessToken();

        return $token !== null && method_exists($token, 'can') && ! $token->can('*');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $data = [
            'id' => $this->id,
            'name' => $this->name,
            'department' => $this->department,
            'job_title' => $this->job_title,
        ];

        if (! self::isLimitedApproverSearch($request)) {
            $data['email'] = $this->email;
        }

        return $data;
    }
}

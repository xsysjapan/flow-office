# 23. 端末管理ユースケース

打刻専用の端末エンティティを作らず、共有Android打刻リーダー・ユーザー個人端末・NFC/生体認証
端末等の外部端末を共通の`devices`モデルで扱う(docs/16-database-schema.md「端末・認証キー・
アプリ連携」、CLAUDE.mdの設計原則12)。端末には所有区分(`owner_type`)と役割(`device_roles`、
複数可)を設定し、役割によって利用可能な操作を制限する。

## UC-D001: 共有端末を登録する

1. 管理者が端末管理画面を開く
2. 「共有端末を追加」を選択する
3. 端末名、端末種別(`device_type`)、端末役割(`device_roles`、複数可)を設定する
4. 所属事業所(`site_id`)、設置場所(`location_name`)を設定する
5. 利用可能な打刻種別(`allowed_punch_types`)、利用可能なユーザー範囲を設定する
6. この端末で打刻した場合に自動反映する勤務形態区分(`default_work_location_type`)を
   任意で設定する(docs/07-usecases-attendance.md「勤務形態区分」参照)
7. オフライン利用可否(`allows_offline`)、位置情報必須可否(`requires_location`)、
   自動判定可否(`punch_type_auto_detection_enabled`)を設定する
8. `device.registered`イベントを記録する
9. `is_active`(内部的には`status=pending_pairing`)で保存し、UC-D002のペアリングへ進む

関連イベント: `device.registered`
関連テーブル: `devices`, `device_roles`

`devices`は`owner_type`にかかわらずCommand/EventStore経由で更新する。登録・ペアリング・停止・
失効等の状態遷移を`device.*`イベントとして`stored_events`に残し、UC-M003の監査ログ画面から
直接参照できるようにする。

## UC-D002: 共有端末をペアリングする

匿名の「ペアリングコード交換」API(誰でも呼び出せる、`device_id`+コードだけで認可する方式)は
持たない。`device.pairing.issue` Permissionと`GLOBAL`スコープを持つ管理者の認証済み
Sanctumトークンだけを認可根拠にし、その場で
短命な一時トークン(claim token)を発行してQRコードとして端末アプリへ渡す
「2段階トークン交換」方式を採用する。非対称鍵(端末が鍵ペアを生成しサーバーへ公開鍵を
登録する方式)は採用せず、既存のSanctum Bearerトークン基盤(トークンの`expires_at`・
`tokens()->delete()`)に寄せることで新しい署名検証基盤を増やさない。

1. 管理者がUC-D001で登録した端末に対し、一時ペアリングトークン(claim token)を発行する
   (`POST /devices/{device}/pairing`。Feature/Permissionガードで保護。管理者本人の
   トークンをそのまま端末へ渡すのではなく、`device:claim-pairing`abilityのみを持つ
   5分間有効なSanctumトークンを新たに発行する。`IssueDevicePairingClaimHandler`)
2. 管理者の画面がclaim tokenをQRコード(`<claim_url>?claim_token=<token>`という単純な
   URL+クエリ文字列)として表示する。端末IDはQRに含めない(サーバー発行のdevice_id
   (内部PK)をQR/人手で運ばせない。claim token自体がSanctumの`personal_access_tokens`に
   紐づく識別子を兼ねる)。JSON形式(`{url, claim_token}`)にすると、汎用のQRリーダー
   (iOSカメラ等)が中のURL部分だけを検出して開こうとし、claim_tokenが失われることが
   あるため、URL自体にクエリ文字列として含める形式にしている。`claim_url`は
   `POST /devices/{device}/pairing`のレスポンスに含まれる。フロント
   エンドが自身の`VITE_API_BASE_URL`から組み立てるわけではないため、サブパス配置
   (例: `https://example.com/flow-office/api`)でも常に正しいURLになる。
   端末アプリがQRのURL文字列からどこまでがAPIのベースかを自力で判別しなくて済むように
   するためで、以後のheartbeat・打刻等のAPIコール先として使う
3. Androidアプリ(または対象端末)がQRを読み取り、`Authorization: Bearer <claim_token>`を
   付けて`POST /devices/pairing/claim`を呼ぶ(`auth:sanctum`+
   `ability:device:claim-pairing`で保護。呼び出し元が有効なclaim tokenの持ち主で
   あることが、この時点で認証済み)
4. サーバーは対象`devices`行の`device_roles`に応じたability(例: `ATTENDANCE_READER`役割
   なら`recorder:punch`)を持つ本トークンを発行する(`$device->createToken('device',
   $abilities)`。`devices`モデルにもSanctumの`HasApiTokens`を付与し、User以外の任意の
   Eloquentモデルにもトークンを発行できるSanctumの仕組みをそのまま使う)。claim token
   自体も含め、この端末の既存トークンはすべて入れ替える(`ClaimDevicePairingHandler`)
5. 平文の本トークンは端末アプリへの応答として一度だけ返す(以降、端末はこのトークンを
   `Authorization: Bearer`として全リクエストに付与する)。この時点で`status=active`にする。
   このレスポンスに`api_base_url`を含め、ペアリング完了後の端末アプリが以後の
   APIコール先を確実に把握できるようにする
6. `device.paired`イベントを記録する
7. 以降、端末アプリは`POST /devices/heartbeat`を10分に1回程度の間隔で送り、定期的に疎通確認
   (`device_heartbeats`の`last_seen_at`/`app_version`の更新。docs/16)を行う。これは高頻度な運用テレメトリでありCommand/
   EventStoreを経由しない(業務上の事実ではないための意図的な例外。system_settings/
   request_typesと同じ「マスタ的な設定の直接更新」の扱いに準ずる)
8. 管理者が端末管理画面で最終通信日時が更新されたことを確認する。`status=active`のまま
   最終通信から30分以上経過している場合、画面側で「疎通途絶」と表示し、実際には稼働して
   いない可能性を管理者に知らせる(`status`自体はサーバー側で書き換えない。あくまで
   画面表示上の判定であり、日次の警告通知は別途`WarnStaleDevicesHandler`(cron)が担う)

### 再ペアリング(ペアリング済み端末の復旧)

Androidアプリの削除・端末の初期化などで本トークンを失った場合、`status=active`のまま
サーバー側にはそれを検知する手段がない。この状態から打刻できるようにするため、管理者は
ペアリング済み(`active`)の端末に対しても`POST /devices/{device}/pairing`を呼び直せる。
既存の本トークンを`tokens()->delete()`で失効させ、端末を一旦`pending_pairing`へ戻した上で
新しいclaim tokenを発行する(`device.pairing_reissued`イベント)。以降はUC-D002のステップ2
以降と同じ流れで再ペアリングし、完了時に改めて`device.paired`が記録され`status=active`へ戻る。
`disabled`/`revoked`の端末はこの経路の対象外。`disabled`の端末はUC-D005の有効化
(`POST /devices/{device}/enable`)で`pending_pairing`に戻せばこの経路に乗せられるが、
`revoked`の端末は恒久的に対象外のままで、UC-D001/UC-D002からの新規登録し直しが必要
(UC-D005参照)。

端末の停止・失効(UC-D005)時は、この端末のSanctumトークンを`tokens()->delete()`で
すべて削除する。未使用のclaim tokenが残っていても、これにより自動的に無効化される。

関連イベント: `device.paired`
関連テーブル: `devices`

### カメラのない端末でのペアリング

claim tokenはQR専用の値ではなく、管理画面上でテキストとしてもコピーできる(一度だけ表示)。
カメラを持たない端末は種類によって次のように使い分ける。

- キーボード入力・コピー&ペーストができる端末(Windows/macOS/Linux・Webブラウザ端末等):
  管理画面の「コピー」ボタンでclaim tokenをコピーし、端末側のセットアップ画面(ローカルの
  管理Web UI等)に貼り付ける。バックエンドの扱いはQRと完全に同じ(同じclaim tokenを使う)
- カメラもキーボードもない組込み機器(NFCリーダー・指紋/顔認証端末・入退室管理端末等):
  端末自身がAPIを直接呼べないことが多いため、設置作業者のノートPC等が代理でclaim tokenを
  使って`POST /devices/pairing/claim`を呼び、得られた本トークンをローカル接続
  (USB・シリアル・ローカルWiFi等、端末メーカー固有のプロビジョニング手段)で端末へ
  書き込む運用とする。この手順自体はUC-D004の外部端末登録と同様、端末メーカー固有の
  詳細設計であり本ドキュメントのスコープ外とする(匿名のコード交換APIを別途用意する
  ことはしない。認可根拠を常に管理者の認証済みトークンに一本化するため)

このトークンには、その端末の`device_roles`に対応するability以外を持たせない(最小権限。
`ATTENDANCE_READER`役割の端末は打刻のみ、`ADMIN_OPERATION`役割を持たない端末は管理系API
(端末管理・認証キー管理・月次締め等)を呼び出せない)。既存のリポジトリはSanctumの
ability(`tokenCan()`)を検証していなかったため、`App\Http\Middleware\EnsureFullAccessOrExplicitAbility`
をAPI全体のグローバルミドルウェアとして追加した。ability`*`を持たない(=限定スコープの)
トークンは、ルートに`ability:`/`abilities:`ミドルウェアが明示的に付与されている場合のみ
アクセスできる(デフォルト拒否)。既存の人間向けトークン(`createToken('api')`、ability`*`)
には影響しない(実装済み。Phase 1)。

## UC-D003: 個人端末を登録する

1. ユーザーが勤怠管理アプリへログインする(既存の個人Sanctumトークンで認証済み)
2. 個人設定から「端末を登録」を選択する
3. 端末名を設定する
4. `POST /users/me/devices`を呼び出し、`owner_type=personal`・`owner_user_id=自分`の
   `devices`行を作成する
5. サーバーが、本人の打刻専用ability(`punch:self`)のみを持つSanctumトークンを発行する
   (UC-D002のclaim token交換は不要。既にログイン済みの本人操作のため)
6. 利用規約と、この端末で可能な操作(下記)を画面に表示し、ユーザーが確認する
7. `device.registered`イベントを記録し、`status=active`にする

関連イベント: `device.registered`
関連テーブル: `devices`

### 個人端末で可能な操作

本人の情報だけを対象とする。

- 自分の出勤・休憩開始・休憩終了・退勤(打刻)
- 自分の勤怠閲覧
- 自分の勤怠修正申請・休暇申請
- 自分の月次勤怠下書き確認・月次勤怠申請

他人の打刻や勤怠編集は許可しない(`punch:self`abilityはトークンの`tokenable`(自分自身)
以外のユーザーを対象にできない)。

## UC-D004: 外部端末を登録する

NFCリーダー・指紋認証端末・顔認証端末・入退室管理端末・他社勤怠システム・Webhook送信元等、
Android以外の機器も共通の`devices`モデル(`device_type`の該当する値、`owner_type=organization_shared`)
で登録する。

1. 管理者が端末管理画面で「外部端末を追加」を選択する
2. 端末種別・端末役割(`EXTERNAL_EVENT_SOURCE`等)・設置場所を設定する
3. 認証方式を選択する(下記のいずれか)
4. 選択した認証方式に応じた認証情報を発行する
5. 付与するAPIスコープ(`device_scopes`)を設定する(`attendance:clock` /
   `attendance:read_current_state` / `attendance:read_result` / `identity:resolve` /
   `device:heartbeat` 等)
6. `device.registered`イベントを記録する
7. 疎通確認を行い、管理者が有効化する

関連イベント: `device.registered`, `device.scope_granted`
関連テーブル: `devices`, `device_scopes`

### 認証方式

外部端末ごとに次のいずれかを選べるようにする(固定のAPIキーだけに依存しない)。

- Sanctumトークン(UC-D002と同じ発行方式。既定の推奨方式)
- APIキー(ヘッダー送信。ハッシュ化して保存し、生値は発行時のみ表示する。
  `authentication_keys`の`key_hash`と同じ考え方を流用する)
- 署名付きリクエスト(将来拡張。本ドキュメントでは詳細設計をスコープ外とする)

外部端末には`device_scopes`で限定的なスコープのみを付与し、月次締めや管理者補正等の
管理系APIは呼び出せないようにする(UC-D002の「最小権限」原則と同じ)。

## UC-D005: 端末を停止・失効する

1. 管理者(個人端末の場合は本人でも可)が対象端末を選ぶ
2. 「停止」または「失効」を選ぶ(停止=一時的、失効=紛失・盗難等で恒久的に無効化)
3. 対応するSanctumトークンを削除する(`$device->tokens()->delete()`)
4. `device.disabled`または`device.revoked`イベントを記録する
5. 失効した端末を再度使う場合は、UC-D001/UC-D002から登録し直す
6. 停止済みの端末を再度使う場合は、管理者(個人端末の場合は本人でも可)が
   `POST /devices/{device}/enable`で有効化する(`device.enabled`イベント。`status`は
   `pending_pairing`に戻り、`disabled_at`はクリアされる)。有効化後はUC-D002の
   ペアリング(`POST /devices/{device}/pairing`)をやり直すことで通常通り復旧できる。
   稼働中(active)・ペアリング待ち(pending_pairing)の端末や、失効(revoked)済みの端末を
   有効化しようとした場合は422になる(停止(disabled)中の端末のみが対象)
7. 停止・失効済みの端末は、管理者が一覧から削除できる(`device.deleted`)。監査証跡
   (`stored_events`、UC-M003の監査ログ)を残すため物理削除はせず論理削除
   (`devices.deleted_at`)のみ行う。稼働中・ペアリング待ちの端末は先に停止/失効させない限り
   削除できない。削除済みの端末は一覧画面の「削除済みを表示」切り替えで確認できる

関連イベント: `device.disabled`, `device.enabled`, `device.revoked`, `device.deleted`
関連テーブル: `devices`

## UC-D006: Android端末を管理者モードにする

社員証NFCのIDは事前には分からず、端末でスキャンするまで判明しない。そのため
Web管理画面からIDを直接入力させるのではなく、共有Android端末(`device_roles`に
`authentication_device`等を持ち、`device_scopes`に`admin:mode`を付与された端末)上で
管理者本人を確認したうえで、その場でスキャンしたNFCを対象社員に登録できるようにする。

### 初回登録(ブートストラップ)

端末をアクティベーション(UC-D002のペアリング)した直後は、管理者ICカードが
1枚も登録されていない状態がありうる。この場合でも、以下の経路で「一時的に」
(=ゼロ件かどうかで機能を出し分けるのではなく、アクティベーションを行った管理者権限を
根拠に常に)登録を開放する。

1. 端末が`GET /devices/me/admin-bootstrap`を呼び、登録経路を判定する
   - ペアリング時に一時トークン(claim token)を発行した管理者
     (`devices.activated_by_user_id`)が現在も`authentication_key.manage` Permissionを持つ場合
     → `mode: "self"`
     (この管理者自身のカードとして登録する)
   - 上記が無い、またはその管理者が既に必要なPermissionを失っている場合 → `mode: "select"`
     (同Permissionを持つユーザー一覧を返し、端末側でどの管理者のカードかを選ばせる)
2. 端末でNFCをスキャンし、`POST /devices/me/admin-bootstrap/authentication-keys`で
   (`mode: "select"`の場合は対象管理者を指定して)登録する
3. 登録と同時にその端末を管理者モードにする(`device_admin_sessions`、
   `device_admin_session.started`、source=`bootstrap`)

### 通常の管理者モード開始・終了

1. 端末で管理者本人の登録済みNFCカードをかざす
   (`POST /devices/me/admin-sessions` に`raw_key_value`を渡す)
2. 認証キーを解決し、持ち主が`authentication_key.manage` Permissionを持つことを確認したうえで、管理者モード
   (`device_admin_sessions`、有効期限あり)を開始する(source=`nfc_tap`)
3. 管理者モード中は、社員一覧(`GET /devices/me/admin/users`)・対象社員の既存の
   認証キー一覧(`GET /devices/me/admin/users/{user}/authentication-keys`)を取得し、
   対象社員を選んでスキャンしたNFCを登録できる
   (`POST /devices/me/admin/users/{user}/authentication-keys`)
4. 管理者モードは有効期限で自動的に終了するほか、`POST
   /devices/me/admin-sessions/current/end`で明示的に終了できる。新たにカードをかざすと
   既存のセッションは終了し、新しいセッションに置き換わる

関連イベント: `device_admin_session.started`, `device_admin_session.ended`,
`authentication_key.issued`
関連テーブル: `devices`(`activated_by_user_id`), `device_admin_sessions`, `authentication_keys`

## 端末管理画面(UI)

### 管理者向け

- 端末一覧(端末名・所有区分・端末種別・役割・事業所・状態・最終通信・アプリバージョン)。
  一覧行から直接行える操作は「詳細へ遷移」「失効」「削除」のみとし、行クリックでも詳細を
  開けるようにする。QRコード表示・停止・再ペアリングなどそれ以外の操作は端末詳細に集約する
- 端末詳細、共有端末追加、ペアリング用QR(claim token)表示、再ペアリング(UC-D002)
- 端末権限(役割・スコープ)設定、設置場所設定。共有端末登録時に選べる役割
  (打刻リーダー/認証端末/入退室管理)と、端末詳細で変更できる役割の選択肢は同じにする
  (登録後に選び直せないと役割の変更手段がなくなるため)
- 端末停止・失効、監査履歴(UC-M003の監査ログ画面から`aggregate_type=device`で参照)
- 停止(disabled)中の端末の有効化(停止解除。`pending_pairing`に戻し、再ペアリングへ進む)

### ユーザー向け(個人端末)

- 自分の端末一覧、個人端末登録、端末名変更
- 最終利用日時、ログアウト(=UC-D005の停止)、端末失効

## 打刻フローとの関係

実際の打刻操作(出勤・休憩開始・休憩終了・退勤、自動判定/手動選択、オフライン対応)は
`docs/07-usecases-attendance.md`のUC-A012「打刻ログを記録する」を参照。端末認証(本ドキュメント)
と打刻の身元解決(`docs/24-usecases-authentication-keys.md`)は別の関心事として分離している
(docs/03-architecture.md 3.5)。

## 端末向けAPIの互換期間(真偽値の改名)

変更セット `20261123-boolean-column-naming` で、端末設定と打刻の真偽値の名前を命名ルールに合わせた。
リポジトリ外の共有Androidアプリが旧名を使うため、端末が呼ぶAPIだけ互換期間を設け、旧名と新名の両方を受け付け・返す。

| 項目 | 新名 | 旧名(互換期間中) | 対象 |
|---|---|---|---|
| 打刻 | `is_offline` | `offline` | `POST /device-punches` の入力、打刻の応答(`AttendancePunchResource`) |
| オフライン利用可否 | `allows_offline` | `allow_offline` | `POST /devices/pairing/claim`・`POST /devices/heartbeat` の応答の端末設定 |
| 位置情報必須可否 | `requires_location` | `require_location` | 同上 |
| 自動判定可否 | `punch_type_auto_detection_enabled` | `auto_detect_punch_type` | 同上 |

- 打刻の入力は`is_offline`を正とし、無ければ`offline`を読む。両方あって値が違えば422にする。
- 打刻の応答は`is_offline`と`offline`の両方を返す。端末設定の応答は新名と旧名の両方を返す(旧名は`DeviceForDeviceAppResource`だけに置く)。
- 管理画面向けの入力API(端末設定の更新など)は、旧名を送られたら422にする(互換期間は設けない)。管理画面と端末アプリの
  配備の順序は`docs/27-release-runbook.md`の3.8(真偽値の命名統一)による。
- 旧名の受付と返却は、端末アプリの更新が済んだ後に別の変更セットで削除する(コードに「端末アプリの更新後に削除する」と書いている)。

## 補正待ちの間の端末

旧形式のイベントの補正(命名統一など。`docs/27-release-runbook.md` 3.8、変更セット`20261124-correction-pending-maintenance`)が済むまでの間は、システムが
「補正待ち」のメンテナンスになり、端末が呼ぶAPI(`POST /device-punches`・`POST /devices/heartbeat`・ペアリング等)は503(`code=correction_pending`)を返す。
端末の打刻は`attendance_punches`へ記録されず、定期の疎通確認(`devices:health-check`)も補正が済むまで飛ばされる。

- 端末アプリが503を受けたときの動き(オフラインの打刻としてローカルにためて再送するか)は、この仕様書・backendのコードのどこにも定められていない
  (docs/07 UC-A012は`is_offline`・`idempotency_key`による再送の吸収を述べるが、ネットワーク断を想定したもの。端末アプリはリポジトリ外)。
  そのため、503でためて再送すると仮定しない。窓の間(配備から補正の完了まで)に押された打刻は、失われるものとして扱う。
- 運用: 配備の前に、共有端末の利用者へ、窓の間は打刻できない旨と、窓の後に勤怠の編集(日次の入力)で入力する旨を案内する(`docs/27` 3.8 手順2)。
  端末アプリが503でためて再送する実装であることを確認できたら、この節を更新する。

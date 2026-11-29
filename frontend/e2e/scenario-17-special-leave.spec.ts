import { expect, test, type Page } from '@playwright/test'
import { loginAs, SCENARIO_USERS } from './support/auth'
import { apiFetch } from './support/api'
import { pickDate, pickUser } from './support/ui'

/**
 * 特別休暇の画面と契約(種別IDはUUID文字列)の結線を、画面操作だけで確かめる。
 *
 * - テスト1: 管理者が特別休暇の種類を作成し、無効化・有効化(更新)できる。
 * - テスト2: 管理者が種類を作成し、対象社員に手動付与する。従業員が特別休暇の申請画面で
 *   その種類を選んで申請し、承認者が承認すると、申請一覧が「承認済み」になり残数が減る。
 *   あわせて申請し直しのクエリ(`?typeId=`)で種類IDのUUIDから種類が復元されることを確かめる。
 *
 * 種類名はテストごとに一意にする(他の実行・他のspecと衝突しないように)。日付は、
 * 付与は今月1日(今日は日付選択の一致が取れないため)、申請はScenarioSeederのシフト予定期間内の
 * 翌月の平日(scenario-03と同じ考え方)。
 * 承認が必要な設定(special_leave_requires_approval)は既定でtrueのため、設定の変更は行わない。
 */

const APPLICANT_NAME = SCENARIO_USERS.punchEmployee
const APPLICANT_EMAIL = 'kenta.takahashi@example.com'
const APPROVER_NAME = SCENARIO_USERS.approver
const APPROVER_EMAIL = 'naoki.watanabe@example.com'

/** 一意な種類名を作る(テストごとの接頭辞+乱数)。 */
function uniqueTypeName(prefix: string): string {
  return `${prefix}${Math.random().toString(36).slice(2, 8)}`
}

/**
 * 今月1日を"YYYY-MM-DD"で返す(付与日に使う)。今日を選ぶと、DatePickerの今日のセルの
 * アクセシブルネームが「今日、2026年11月29日日曜日」になり、`pickDate`(support/ui.ts)の
 * 「^年月日」の一致で見つからないため、今日以外の日を使う。
 */
function firstDayOfCurrentMonth(): string {
  const now = new Date()
  const mm = String(now.getMonth() + 1).padStart(2, '0')
  return `${now.getFullYear()}-${mm}-01`
}

/**
 * ScenarioSeederのシフト予定期間(前後1か月)に収まる翌月の平日をランダムに選ぶ
 * (scenario-03-paid-leave.spec.tsの`randomWorkingDate`と同じ規則)。
 */
function randomNextMonthWorkingDate(): string {
  const now = new Date()
  const nextMonthStart = new Date(now.getFullYear(), now.getMonth() + 1, 1)
  const daysInNextMonth = new Date(nextMonthStart.getFullYear(), nextMonthStart.getMonth() + 1, 0).getDate()
  const day = 1 + Math.floor(Math.random() * (daysInNextMonth - 3))
  const date = new Date(nextMonthStart.getFullYear(), nextMonthStart.getMonth(), day)
  while (date.getDay() === 0 || date.getDay() === 6) {
    date.setDate(date.getDate() + 1)
  }
  return date.toISOString().slice(0, 10)
}

/** 特別休暇の種類を管理画面(`/admin/special-leave`)の「特別休暇の種類」カードから追加する。 */
async function addSpecialLeaveTypeOnAdminPage(page: Page, name: string): Promise<void> {
  await page.goto('/admin/special-leave')
  await expect(page.getByText('読み込み中...')).toHaveCount(0)
  await page.getByLabel('種類名(例: 誕生日休暇、代休)', { exact: true }).fill(name)
  await page.getByRole('button', { name: '追加する', exact: true }).click()
  await expect(page.locator('li', { hasText: name })).toBeVisible()
}

test('管理者が特別休暇の種類を作成し、無効化・有効化できる', async ({ page }) => {
  test.setTimeout(120000)
  const name = uniqueTypeName('E2E特別休暇種別')

  await loginAs(page, SCENARIO_USERS.admin)
  await addSpecialLeaveTypeOnAdminPage(page, name)

  const row = page.locator('li', { hasText: name })
  await expect(row.getByText('有効', { exact: true })).toBeVisible()
  await expect(row.getByText('要付与', { exact: true })).toBeVisible()

  // 無効にする(行末の「⋯」メニュー。確認なしで即実行される)。
  await page.getByRole('button', { name: `${name}の操作` }).click()
  await page.getByRole('menuitem', { name: '無効にする' }).click()
  await expect(row.getByText('無効', { exact: true })).toBeVisible()

  // 有効に戻す。
  await page.getByRole('button', { name: `${name}の操作` }).click()
  await page.getByRole('menuitem', { name: '有効にする' }).click()
  await expect(row.getByText('有効', { exact: true })).toBeVisible()
})

test('種類を作成して手動付与し、従業員が申請・承認まで進むと残数が減り、申請し直しで種類が復元される', async ({
  browser,
}) => {
  test.setTimeout(180000)
  const adminContext = await browser.newContext()
  const applicantContext = await browser.newContext()
  const approverContext = await browser.newContext()

  try {
    const adminPage = await adminContext.newPage()
    const applicantPage = await applicantContext.newPage()
    const approverPage = await approverContext.newPage()

    // 1. 管理者: 種類を作成し、対象社員に手動付与する(画面の「手動付与」カード。付与は5日)。
    const typeName = uniqueTypeName('E2E特別休暇付与')
    await loginAs(adminPage, SCENARIO_USERS.admin)
    await addSpecialLeaveTypeOnAdminPage(adminPage, typeName)

    await pickUser(adminPage, '付与対象', APPLICANT_NAME, APPLICANT_EMAIL, { exact: true })
    // 管理画面には付与ルールの「特別休暇の種類」も並ぶため、手動付与カードの選択欄をidで指定する。
    await adminPage.locator('#special-leave-grant-type').selectOption({ label: typeName })
    await pickDate(adminPage, '付与日', firstDayOfCurrentMonth(), { exact: true })
    await adminPage.locator('#special-leave-grant-granted-days').fill('5')
    await adminPage.getByRole('button', { name: '1名に付与する', exact: true }).click()
    await adminPage.getByRole('dialog').getByRole('button', { name: '付与する', exact: true }).click()

    // 対象社員の付与一覧の行(「種類名: 付与日 〜 失効 / 残N日」)。種類名だけの行(種類の一覧)とは区別する。
    const grantRow = adminPage.locator('li').filter({ hasText: new RegExp(`${typeName}: .*残5日`) })
    await expect(grantRow).toBeVisible()

    // 2. 従業員: 特別休暇の申請画面で種類を選び、承認者を指定して申請する。
    await loginAs(applicantPage, APPLICANT_NAME)
    const types = await apiFetch<Array<{ id: string; name: string }>>(applicantPage, '/special-leave/types')
    const typeId = types.find((type) => type.name === typeName)?.id
    if (!typeId) throw new Error(`E2E: 特別休暇の種類が見つからない: ${typeName}`)

    let targetDate: string | undefined
    for (let attempt = 0; attempt < 20 && targetDate === undefined; attempt++) {
      const candidate = randomNextMonthWorkingDate()
      try {
        await applicantPage.goto('/special-leave')
        await expect(applicantPage.getByText('読み込み中...')).toHaveCount(0)

        await applicantPage.getByLabel('特別休暇の種類', { exact: true }).selectOption({ label: typeName }, { timeout: 30000 })
        await pickDate(applicantPage, '対象日', candidate, { exact: true })
        await applicantPage.getByLabel('取得単位').selectOption({ label: '全休' }, { timeout: 30000 })
        await pickUser(applicantPage, '承認者', APPROVER_NAME, APPROVER_EMAIL, { timeout: 30000 })
        await applicantPage.getByRole('button', { name: '申請する', exact: true }).click({ timeout: 30000 })

        const submittedRow = applicantPage
          .locator('li', { hasText: candidate })
          .getByRole('status', { name: '申請中' })
        const formError = applicantPage.getByRole('alert')
        const result = await Promise.race([
          submittedRow
            .waitFor({ state: 'visible', timeout: 15000 })
            .then(() => 'submitted' as const)
            .catch(() => null),
          formError
            .waitFor({ state: 'visible', timeout: 15000 })
            .then(() => 'error' as const)
            .catch(() => null),
        ])
        if (result === 'submitted') targetDate = candidate
      } catch {
        // 入力・送信の一時的な失敗(候補表示待ちのタイムアウト等)は日を変えて再試行する。
      }
    }
    if (targetDate === undefined) {
      throw new Error('特別休暇の申請に20回試行しても成功しなかった(重複日との衝突が続いた可能性)')
    }

    // 3. 承認者: 承認する。
    await loginAs(approverPage, APPROVER_NAME)
    await approverPage.goto('/approvals')
    const approvalRow = approverPage.getByRole('row', { name: new RegExp(targetDate) })
    await expect(approvalRow).toBeVisible()
    await approvalRow.getByRole('button', { name: new RegExp(targetDate) }).click()
    await approverPage.getByRole('button', { name: '承認する' }).click()
    await approverPage.getByRole('dialog', { name: 'この申請を承認しますか?' }).getByRole('button', { name: '承認する' }).click()
    await expect(approverPage.getByRole('status', { name: '承認済み' })).toBeVisible()

    // 4. 従業員: 申請一覧が承認済みになり、残数が1日減っている。
    await applicantPage.goto('/special-leave')
    await expect(
      applicantPage.locator('li', { hasText: targetDate }).getByRole('status', { name: '承認済み' }),
    ).toBeVisible()
    await expect(applicantPage.locator('li', { hasText: typeName }).first()).toContainText(`${typeName}: 残り4日`)

    // 5. 申請し直しのクエリ(typeId=種類のUUID)で、種類の選択が復元される。
    await applicantPage.goto(`/special-leave?typeId=${typeId}`)
    await expect(applicantPage.getByLabel('特別休暇の種類', { exact: true })).toHaveValue(typeId)
  } finally {
    await adminContext.close()
    await applicantContext.close()
    await approverContext.close()
  }
})

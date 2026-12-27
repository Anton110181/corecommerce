<?php

declare(strict_types=1);

namespace App\Profit;

use App\Services\CurrencyService;
use App\Support\Money;
use CoreCommerce\Core\Database\Connection;
use DateTimeImmutable;

/**
 * Operating expenses of the shop (table expenses): what is not the purchase of goods, for example rent or advertising.
 * An expense is kept in the currency the shop had when it was entered. Errors are translation keys.
 */
final class ExpenseService
{
    public const CATEGORY_MAX = 100;
    public const COMMENT_MAX = 255;

    public function __construct(private CurrencyService $currencies)
    {
    }

    /** @return array<int, array{id: int, spent_on: string, category: string, amount: string, currency: string, comment: string, created_at: string}> newest first; both days included */
    public function between(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $table = Connection::getQuotedTableName('expenses');
        $stmt = Connection::getInstance()->prepare("SELECT id, spent_on, category, amount, currency, comment, created_at FROM {$table} WHERE spent_on >= ? AND spent_on <= ? ORDER BY spent_on DESC, id DESC");
        $stmt->execute([$from->format('Y-m-d'), $to->format('Y-m-d')]);

        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'comment' => (string) $r['comment']] + $r, $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** @return string[] the categories used so far, for the suggestions of the form */
    public function categories(): array
    {
        $table = Connection::getQuotedTableName('expenses');

        return Connection::getInstance()->query("SELECT DISTINCT category FROM {$table} ORDER BY category LIMIT 200")->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * @param array<string, mixed> $input spent_on, category, amount, comment
     * @param DateTimeImmutable $today the latest day an expense may have
     * @return array{errors: array<string, string>, values: array<string, string>} no errors = saved
     */
    public function add(array $input, ?int $userId, DateTimeImmutable $today): array
    {
        $text = static fn (string $key): string => is_string($input[$key] ?? null) ? trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $input[$key]) ?? '') : '';
        $values = ['spent_on' => $text('spent_on'), 'category' => $text('category'), 'amount' => $text('amount'), 'comment' => $text('comment')];
        $errors = [];
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $values['spent_on']);

        if ($date === false || $date->format('Y-m-d') !== $values['spent_on'] || $values['spent_on'] < '2000-01-01' || $values['spent_on'] > $today->format('Y-m-d')) {
            $errors['spent_on'] = 'error_expense_date';
        }

        if ($values['category'] === '' || mb_strlen($values['category']) > self::CATEGORY_MAX) {
            $errors['category'] = 'error_expense_category';
        }

        $currency = $this->currencies->current();
        $amount = str_replace(',', '.', Money::clean($values['amount']));

        if (!preg_match(Money::pattern($currency->decimals), $amount) || Money::cents($amount) < 1) {
            $errors['amount'] = 'error_expense_amount';
        }

        if (mb_strlen($values['comment']) > self::COMMENT_MAX) {
            $errors['comment'] = 'error_expense_comment';
        }

        if ($errors === []) {
            $table = Connection::getQuotedTableName('expenses');
            Connection::getInstance()->prepare("INSERT INTO {$table} (spent_on, category, amount, currency, comment, user_id) VALUES (?, ?, ?, ?, ?, ?)")
                ->execute([$values['spent_on'], $values['category'], Money::format(Money::cents($amount)), $currency->code, $values['comment'] !== '' ? $values['comment'] : null, $userId]);
        }

        return ['errors' => $errors, 'values' => $values];
    }

    public function delete(int $id): bool
    {
        $table = Connection::getQuotedTableName('expenses');
        $stmt = Connection::getInstance()->prepare("DELETE FROM {$table} WHERE id = ?");
        $stmt->execute([$id]);

        return $stmt->rowCount() === 1;
    }
}

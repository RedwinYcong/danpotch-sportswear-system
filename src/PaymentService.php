<?php

declare(strict_types=1);

final class PaymentServiceException extends RuntimeException
{
    public function __construct(
        public string $errorCode,
        public string $safeMessage,
        public int $httpStatus
    ) {
        parent::__construct($safeMessage);
    }
}

final class PaymentService
{
    /** @return array<int, array<string, mixed>> */
    public static function all(): array
    {
        $statement = Database::connection()->query(
            self::paymentSelect() . ' ORDER BY p.payment_date DESC, p.id DESC'
        );

        return array_map(
            static fn (array $record): array => self::hydrate($record),
            $statement->fetchAll()
        );
    }

    /** @return array<string, mixed> */
    public static function find(mixed $id): array
    {
        $id = self::validateId($id);
        $record = self::findRecord(Database::connection(), $id);
        if ($record === null) {
            self::notFound();
        }

        return self::hydrate($record);
    }

    private static function paymentSelect(): string
    {
        return 'SELECT p.id, p.order_id, p.payment_type, p.payment_date, p.amount, p.method, '
            . 'p.reference_number, p.notes, p.recorded_by, u.full_name AS recorded_by_name, '
            . 'p.created_at, p.updated_at '
            . 'FROM payments p LEFT JOIN users u ON u.id = p.recorded_by ';
    }

    /** @return array<string, mixed>|null */
    private static function findRecord(PDO $pdo, string $id): ?array
    {
        $statement = $pdo->prepare(self::paymentSelect() . 'WHERE p.id = :id');
        $statement->execute(['id' => $id]);
        $record = $statement->fetch();

        return is_array($record) ? $record : null;
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function hydrate(array $record): array
    {
        return [
            'id' => (string) $record['id'],
            'orderId' => (string) $record['order_id'],
            'paymentType' => (string) $record['payment_type'],
            'paymentDate' => (string) $record['payment_date'],
            'date' => (string) $record['payment_date'],
            'amount' => (string) $record['amount'],
            'method' => (string) $record['method'],
            'referenceNumber' => $record['reference_number'] === null
                ? null
                : (string) $record['reference_number'],
            'notes' => $record['notes'] === null ? null : (string) $record['notes'],
            'recordedBy' => $record['recorded_by'] === null ? null : (string) $record['recorded_by'],
            'recordedByName' => $record['recorded_by_name'] === null
                ? null
                : (string) $record['recorded_by_name'],
            'createdAt' => (string) $record['created_at'],
            'updatedAt' => (string) $record['updated_at'],
        ];
    }

    private static function validateId(mixed $id): string
    {
        if (!is_string($id) || trim($id) === '' || strlen($id) > 40) {
            self::invalidInput('A valid payment ID is required.');
        }

        return trim($id);
    }

    private static function invalidInput(string $message): never
    {
        throw new PaymentServiceException('VALIDATION_FAILED', $message, 422);
    }

    private static function notFound(): never
    {
        throw new PaymentServiceException('PAYMENT_NOT_FOUND', 'Payment not found.', 404);
    }
}

<?php

function ayushman_ensure_payment_schema(PDO $pdo, bool $jsonResponse = false): void
{
    $lockName = 'jan_seva_ayushman_payment_schema';

    try {
        $lockStatement = $pdo->prepare('SELECT GET_LOCK(?, 10)');
        $lockStatement->execute([$lockName]);
        if ((int) $lockStatement->fetchColumn() !== 1) {
            throw new RuntimeException('Could not acquire the Ayushman schema migration lock.');
        }

        try {
            $columnsStatement = $pdo->prepare(
                'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
                 FROM INFORMATION_SCHEMA.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
            );
            $columnsStatement->execute(['ayushman_applications']);
            $columns = [];
            foreach ($columnsStatement->fetchAll(PDO::FETCH_ASSOC) as $column) {
                $columns[$column['COLUMN_NAME']] = $column;
            }

            if (!$columns || !isset($columns['status'])) {
                throw new RuntimeException('The ayushman_applications table or its status column is missing.');
            }

            $alterations = [];
            $statusColumn = $columns['status'];
            $statusType = (string) $statusColumn['COLUMN_TYPE'];
            if (preg_match('/^enum\((.*)\)$/i', $statusType, $matches) === 1) {
                $statusValues = str_getcsv($matches[1], ',', "'", '\\');
                if (!in_array('payment_pending', $statusValues, true)) {
                    array_unshift($statusValues, 'payment_pending');
                    $quotedValues = [];
                    foreach ($statusValues as $statusValue) {
                        $quotedValue = $pdo->quote($statusValue);
                        if (!is_string($quotedValue)) {
                            throw new RuntimeException('Could not safely prepare the application status migration.');
                        }
                        $quotedValues[] = $quotedValue;
                    }

                    $nullable = $statusColumn['IS_NULLABLE'] === 'YES' ? ' NULL' : ' NOT NULL';
                    $default = '';
                    if ($statusColumn['COLUMN_DEFAULT'] !== null) {
                        $quotedDefault = $pdo->quote((string) $statusColumn['COLUMN_DEFAULT']);
                        if (!is_string($quotedDefault)) {
                            throw new RuntimeException('Could not safely preserve the application status default.');
                        }
                        $default = ' DEFAULT ' . $quotedDefault;
                    }
                    $alterations[] = 'MODIFY COLUMN `status` ENUM(' . implode(', ', $quotedValues) . ')' . $nullable . $default;
                }
            }

            $requiredColumns = [
                'payment_status' => '`payment_status` VARCHAR(20) NULL DEFAULT NULL',
                'payment_id' => '`payment_id` VARCHAR(100) NULL',
                'razorpay_order_id' => '`razorpay_order_id` VARCHAR(100) NULL',
            ];
            foreach ($requiredColumns as $columnName => $definition) {
                if (!isset($columns[$columnName])) {
                    $alterations[] = 'ADD COLUMN ' . $definition;
                }
            }

            if ($alterations) {
                $pdo->exec('ALTER TABLE `ayushman_applications` ' . implode(', ', $alterations));
            }
        } finally {
            try {
                $releaseStatement = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                $releaseStatement->execute([$lockName]);
                if ((int) $releaseStatement->fetchColumn() !== 1) {
                    error_log('Ayushman schema migration lock was not released by this connection.');
                }
            } catch (Throwable $releaseError) {
                error_log('Unable to release Ayushman schema migration lock: ' . $releaseError->getMessage());
            }
        }
    } catch (Throwable $error) {
        error_log('Ayushman payment schema migration failed: ' . $error->getMessage());
        http_response_code(503);

        if ($jsonResponse) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => false,
                'message' => 'Ayushman service setup is temporarily unavailable. Please try again later.',
            ]);
        } else {
            header('Content-Type: text/html; charset=utf-8');
            echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Service unavailable</title>'
                . '<body><h1>Ayushman service temporarily unavailable</h1>'
                . '<p>Database setup could not be completed. Please try again later or contact support.</p></body></html>';
        }
        exit;
    }
}

<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Database;

use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\StatementInterface;

/**
 * Runs a select query and insists on a statement.
 *
 * SelectInterface::execute() is declared to return NULL on failure, which no
 * driver does for a select; this turns that case into an exception instead of
 * a call on NULL further down.
 */
final class Query {

  /**
   * Executes a select query.
   *
   * @param \Drupal\Core\Database\Query\SelectInterface $query
   *   The query.
   *
   * @return \Drupal\Core\Database\StatementInterface<mixed>
   *   The statement.
   *
   * @throws \RuntimeException
   *   When the driver returns no statement.
   */
  public static function run(SelectInterface $query): StatementInterface {
    $statement = $query->execute();
    if (!$statement instanceof StatementInterface) {
      throw new \RuntimeException('The database returned no result for a select query.');
    }
    return $statement;
  }

}

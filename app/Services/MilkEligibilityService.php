<?php
declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use PDO;

final class MilkEligibilityService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array<int, array{id:int,tag:string,name:?string,breed:?string}> */
    public function getEligibleAnimals(int $farmId): array
    {
        if ($farmId <= 0) {
            throw new InvalidArgumentException('A valid farm is required.');
        }

        $statement = $this->pdo->prepare("SELECT id, tag, name, breed
            FROM animals
            WHERE farm_id = :farm_id
              AND species_code = 'cattle'
              AND sex = 'female'
              AND lifecycle_status = 'active'
              AND lactation_status = 'in_milk'
            ORDER BY tag_normalized ASC, id ASC");
        $statement->execute(['farm_id' => $farmId]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}

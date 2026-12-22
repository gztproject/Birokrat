<?php

namespace App\Entity\Organization;

use Doctrine\Persistence\ManagerRegistry;

class OrganizationCodeFactory
{
   private $__entity = null;
   private $__doctrine = null;

   public function __construct(string $entity, ManagerRegistry $doctrine)
   {
   	$this->__entity = $entity;
   	$this->__doctrine = $doctrine;
   }

   public static function factory(string $entity, ManagerRegistry $doctrine)
   {
   	return new OrganizationCodeFactory($entity, $doctrine);
   }

   /**
    * Next free numeric code. Codes are stored as text, so the highest one is
    * found by value rather than by sort order ("9" sorts after "10"), and codes
    * that are not numbers are skipped instead of breaking the page.
    */
   public function generate(): String
   {
   	$codes = $this->__doctrine->getRepository($this->__entity)
   		->createQueryBuilder('o')
   		->select('o.code')
   		->getQuery()
   		->getSingleColumnResult();

   	$highest = 0;
   	foreach ($codes as $code) {
   		if (is_string($code) && ctype_digit($code)) {
   			$highest = max($highest, (int) $code);
   		}
   	}

   	return (string) ($highest + 1);
   }

}
<?php declare(strict_types=1);

namespace AdvancedSearch\Doctrine;

use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;

/**
 * Get the title of a linked resource, without the joins of the subclasses.
 *
 * ADVANCEDSEARCH_RESOURCE_TITLE(value.valueResource)
 *
 * A doctrine join on a resource joins all the tables of its subclasses (item,
 * media, item set, annotation...), that is slow on big bases when the resource
 * is used only to sort. The doctrine filters, in particular the visibility, are
 * applied.
 */
class ResourceTitle extends FunctionNode
{
    public $resource;

    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);
        $this->resource = $parser->ArithmeticPrimary();
        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }

    public function getSql(SqlWalker $sqlWalker): string
    {
        $resource = $this->resource->dispatch($sqlWalker);
        $em = $sqlWalker->getEntityManager();
        $metadata = $em->getClassMetadata(\Omeka\Entity\Resource::class);
        $constraints = [];
        foreach ($em->getFilters()->getEnabledFilters() as $filter) {
            $constraint = $filter->addFilterConstraint($metadata, 'as_rt');
            if ($constraint !== '') {
                $constraints[] = "($constraint)";
            }
        }
        return "(SELECT `as_rt`.`title` FROM `resource` `as_rt` WHERE `as_rt`.`id` = $resource"
            . ($constraints ? ' AND ' . implode(' AND ', $constraints) : '')
            . ')';
    }
}

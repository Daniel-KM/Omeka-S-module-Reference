<?php declare(strict_types=1);

namespace Reference\Entity;

use DateTime;
use Omeka\Entity\AbstractEntity;

/**
 * A result of the references kept because it is slow to compute.
 *
 * @see \Reference\Stdlib\ResultsCache
 *
 * @Entity
 * @Table(
 *     name="reference_cache",
 *     indexes={
 *         @Index(
 *             name="idx_created",
 *             columns={"created"}
 *         )
 *     }
 * )
 */
class Cache extends AbstractEntity
{
    /**
     * The hash of the method, of the visibility and of the arguments.
     *
     * @var string
     *
     * @Id
     * @Column(
     *     type="string",
     *     length=32
     * )
     */
    protected $id;

    /**
     * @var DateTime
     *
     * @Column(
     *     type="datetime"
     * )
     */
    protected $created;

    /**
     * The method, the visibility, the metadata, the query and the options.
     *
     * @var array
     *
     * @Column(
     *     type="json"
     * )
     */
    protected $args;

    /**
     * @var array
     *
     * @Column(
     *     type="json"
     * )
     */
    protected $data;

    public function getId()
    {
        return $this->id;
    }

    public function setCreated(DateTime $created): self
    {
        $this->created = $created;
        return $this;
    }

    public function getCreated(): DateTime
    {
        return $this->created;
    }

    public function setArgs(array $args): self
    {
        $this->args = $args;
        return $this;
    }

    public function getArgs(): array
    {
        return $this->args;
    }

    public function setData(array $data): self
    {
        $this->data = $data;
        return $this;
    }

    public function getData(): array
    {
        return $this->data;
    }
}

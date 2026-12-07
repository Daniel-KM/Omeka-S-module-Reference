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
 *             name="idx_group",
 *             columns={"group_key"}
 *         ),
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
     * The hash of the visibility, of the fields and of the query, so the
     * results of a same block share it.
     *
     * @var string
     *
     * @Column(
     *     name="group_key",
     *     type="string",
     *     length=32
     * )
     */
    protected $groupKey;

    /**
     * @var DateTime
     *
     * @Column(
     *     type="datetime"
     * )
     */
    protected $created;

    /**
     * The job that rebuilds the result, if any, or 0 while it is dispatched.
     *
     * @var int|null
     *
     * @Column(
     *     name="job_id",
     *     type="integer",
     *     nullable=true
     * )
     */
    protected $jobId;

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
     * The result, or null when it is prepared in a job.
     *
     * @var array|null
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

    public function getGroupKey(): string
    {
        return $this->groupKey;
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

    public function getJobId(): ?int
    {
        return $this->jobId;
    }

    public function getArgs(): array
    {
        return $this->args;
    }

    public function setData(?array $data): self
    {
        $this->data = $data;
        return $this;
    }

    public function getData(): ?array
    {
        return $this->data;
    }
}

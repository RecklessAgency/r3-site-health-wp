<?php

namespace Reckless\SiteHealthWP;

final class Result {

	/** @var int */
	private $count;

	/** @var array<int, int|string> */
	private $ids;

	/** @var array<string, mixed> */
	private $meta;

	/** @var bool */
	private $snapshot;

	/** @var string|null */
	private $skipped;

	/**
	 * @param int                    $count    Exact number of matching records.
	 * @param array<int, int|string> $ids      Matching record IDs (capped on output).
	 * @param array<string, mixed>   $meta     Small facts: totals, per-hour peaks, statuses.
	 * @param bool                   $snapshot True when the check reports the current state and not changes in the
	 *                                         window (for example who holds a privileged role). The agent compares
	 *                                         snapshots day to day.
	 */
	public function __construct( int $count, array $ids = array(), array $meta = array(), bool $snapshot = false ) {
		$this->count    = $count;
		$this->ids      = $ids;
		$this->meta     = $meta;
		$this->snapshot = $snapshot;
	}

	/**
	 * The check does not apply to this site (for example WooCommerce is not
	 * active). The reason must be a fixed string from the code.
	 */
	public static function skipped( string $reason ): self {
		$result          = new self( 0 );
		$result->skipped = $reason;

		return $result;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function to_array( int $max_ids ): array {
		if ( null !== $this->skipped ) {
			return array( 'skipped' => $this->skipped );
		}

		$ids = array_values( $this->ids );

		return array(
			'count'         => $this->count,
			'snapshot'      => $this->snapshot,
			'ids'           => array_slice( $ids, 0, $max_ids ),
			'ids_truncated' => count( $ids ) > $max_ids,
			'meta'          => $this->meta,
		);
	}
}

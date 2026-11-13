<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core\Categories;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creating, moving and removing category nodes — the rules that keep a tree a tree.
 *
 * There are exactly two, and both are the kind that fail silently when they are missing:
 *
 *  - **A node may not become its own ancestor.** A → B → C, then A moved under C, makes a ring with
 *    no root. Nothing errors; every query that climbs the tree simply spins, and the screen stops
 *    rendering with nothing to explain why.
 *  - **Deleting a node must not orphan what was inside it.** Children left pointing at a parent that
 *    is gone vanish from a sidebar built by walking down from the roots — the rows are still there,
 *    still returned by a flat query, and unreachable in the UI for ever.
 *
 * A subclass supplies the repository and, if it owns anything else filed under a node, overrides
 * {@see before_delete()} to move that too.
 */
abstract class CategoryService {

	/**
	 * The tree this service manages.
	 */
	abstract protected function repository(): CategoryRepository;

	/**
	 * Every node, flat and ordered.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all(): array {
		return $this->repository()->all();
	}

	/**
	 * @param int $id Node.
	 *
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		$row = $this->repository()->find( $id );

		return null === $row ? null : $this->repository()->cast( $row );
	}

	/**
	 * This node and everything under it — what a "filed under X" filter wants.
	 *
	 * @param int $id Node.
	 *
	 * @return int[]
	 */
	public function subtree( int $id ): array {
		return $this->repository()->subtree( $id );
	}

	/**
	 * @param array<string, mixed> $input Raw, untrusted payload.
	 *
	 * @return int|WP_Error
	 */
	public function create( array $input ): int|WP_Error {
		$data = $this->sanitize( $input );

		if ( $data instanceof WP_Error ) {
			return $data;
		}

		if ( '' === (string) ( $data['name'] ?? '' ) ) {
			return $this->needs_a_name();
		}

		$id = $this->repository()->insert( $data );

		return $id > 0
			? $id
			: new WP_Error(
				'plugixa_crm_insert_failed',
				__( 'The category could not be saved.', 'plugixa-crm' ),
				array( 'status' => 500 )
			);
	}

	/**
	 * @param int                  $id    Node.
	 * @param array<string, mixed> $input Raw, untrusted payload.
	 *
	 * @return true|WP_Error
	 */
	public function update( int $id, array $input ): true|WP_Error {
		if ( null === $this->repository()->find( $id ) ) {
			return $this->not_found();
		}

		$data = $this->sanitize( $input, $id );

		if ( $data instanceof WP_Error ) {
			return $data;
		}

		if ( array_key_exists( 'name', $input ) && '' === (string) ( $data['name'] ?? '' ) ) {
			return $this->needs_a_name();
		}

		if ( array() !== $data && ! $this->repository()->update( $id, $data ) ) {
			return new WP_Error(
				'plugixa_crm_update_failed',
				__( 'The category could not be saved.', 'plugixa-crm' ),
				array( 'status' => 500 )
			);
		}

		return true;
	}

	/**
	 * Remove a node, moving everything that was inside it up to its parent.
	 *
	 * @param int $id Node.
	 */
	public function delete( int $id ): bool {
		$node = $this->repository()->find( $id );

		if ( null === $node ) {
			return false;
		}

		$parent = null === $node['parent_id'] ? null : (int) $node['parent_id'];

		// Whatever else the owning module files under a node — documents, articles — moves first,
		// while the node is still there to be read.
		$this->before_delete( $id, $parent );

		$this->repository()->reparent_children( $id, $parent );

		return $this->remove( $id );
	}

	/**
	 * How a node actually goes away.
	 *
	 * The trash, by default — the same as every other record. Document folders override this to purge,
	 * because a folder is a label rather than a record: nothing is filed *in* it once its contents have
	 * moved up, there is no folder screen to restore it from, and a trashed one would be a row nobody
	 * can ever see or reach again.
	 *
	 * @param int $id Node.
	 */
	protected function remove( int $id ): bool {
		return $this->repository()->delete( $id );
	}

	/**
	 * A hook for whatever else lives under a node.
	 *
	 * Called BEFORE the children move and before the node goes, so an implementation can still read
	 * the node it is emptying.
	 *
	 * @param int      $id     The node being removed.
	 * @param int|null $parent Where its contents should go.
	 */
	protected function before_delete( int $id, ?int $parent ): void {
		unset( $id, $parent );
	}

	/**
	 * Clean a payload, and refuse a parent that would make a ring.
	 *
	 * @param array<string, mixed> $input Raw payload.
	 * @param int|null             $id    The node being updated, or null on create.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	protected function sanitize( array $input, ?int $id = null ): array|WP_Error {
		$data = array();

		if ( array_key_exists( 'name', $input ) ) {
			$data['name'] = sanitize_text_field( (string) $input['name'] );
		}

		if ( array_key_exists( 'description', $input ) ) {
			$data['description'] = sanitize_text_field( (string) $input['description'] );
		}

		if ( array_key_exists( 'position', $input ) ) {
			$data['position'] = (int) $input['position'];
		}

		if ( array_key_exists( 'parent_id', $input ) ) {
			$parent = $this->clean_parent( $input['parent_id'] );

			if ( $parent instanceof WP_Error ) {
				return $parent;
			}

			if ( null !== $id ) {
				$cycle = $this->assert_no_cycle( $id, $parent );

				if ( $cycle instanceof WP_Error ) {
					return $cycle;
				}
			}

			$data['parent_id'] = $parent;
		}

		return $data;
	}

	/**
	 * @param mixed $raw Submitted parent.
	 *
	 * @return int|null|WP_Error
	 */
	protected function clean_parent( mixed $raw ): int|null|WP_Error {
		$parent = (int) $raw;

		if ( $parent <= 0 ) {
			return null;
		}

		if ( null === $this->repository()->find( $parent ) ) {
			return $this->refuse_parent( $this->messages()['no_parent'] );
		}

		return $parent;
	}

	/**
	 * A node may not end up inside itself.
	 *
	 * ASKS THE CLOSURE TABLE RATHER THAN WALKING PARENTS. "Is the proposed parent already beneath
	 * me?" is one indexed lookup, and it cannot loop for ever on data that is already broken — which
	 * a walk can, and which is exactly the situation this check exists for.
	 *
	 * @param int      $id     The node being moved.
	 * @param int|null $parent Its proposed parent.
	 *
	 * @return true|WP_Error
	 */
	protected function assert_no_cycle( int $id, ?int $parent ): true|WP_Error {
		if ( null === $parent ) {
			return true;
		}

		if ( $parent === $id ) {
			return $this->refuse_parent( $this->messages()['inside_itself'] );
		}

		return in_array( $parent, $this->repository()->descendants( $id ), true )
			? $this->refuse_parent( $this->messages()['inside_own_child'] )
			: true;
	}

	/**
	 * What this tree calls itself, as whole sentences.
	 *
	 * WHOLE SENTENCES, NOT A NOUN SPLICED INTO ONE. Interpolating "folder" or "category" into a shared
	 * template is the version of this that a translator cannot fix: word order, articles and gender all
	 * depend on the noun in most languages, so the sentence has to be translatable as a sentence.
	 *
	 * A subclass overrides whichever of the five it needs; the defaults read as categories because that
	 * is what three of the four trees in EspoCRM are.
	 *
	 * @return array<string, string>
	 */
	protected function messages(): array {
		return array(
			'needs_a_name'     => __( 'A category needs a name.', 'plugixa-crm' ),
			'not_found'        => __( 'That category does not exist.', 'plugixa-crm' ),
			'no_parent'        => __( 'That parent category does not exist.', 'plugixa-crm' ),
			'inside_itself'    => __( 'A category cannot be inside itself.', 'plugixa-crm' ),
			'inside_own_child' => __( 'That would put the category inside one of its own children.', 'plugixa-crm' ),
		);
	}

	/**
	 * @param string $message What to tell the caller.
	 */
	protected function refuse_parent( string $message ): WP_Error {
		return new WP_Error( 'plugixa_crm_invalid_parent', $message, array( 'status' => 422 ) );
	}

	/**
	 * @return WP_Error
	 */
	protected function needs_a_name(): WP_Error {
		return new WP_Error(
			'plugixa_crm_invalid_name',
			$this->messages()['needs_a_name'],
			array( 'status' => 422 )
		);
	}

	/**
	 * @return WP_Error
	 */
	protected function not_found(): WP_Error {
		return new WP_Error(
			'plugixa_crm_not_found',
			$this->messages()['not_found'],
			array( 'status' => 404 )
		);
	}
}

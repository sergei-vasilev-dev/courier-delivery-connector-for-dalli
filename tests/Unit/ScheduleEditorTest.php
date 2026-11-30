<?php
/**
 * Tests for the delivery time editor on the order screen.
 *
 * @package DalliDelivery
 */

namespace DalliDelivery\Tests\Unit;

use DalliDelivery\Admin\ScheduleEditor;
use DalliDelivery\Tests\TestCase;

class ScheduleEditorTest extends TestCase {

	public function test_accepts_today_and_later(): void {
		$this->assertSame(
			array(
				'date' => '2026-12-02',
				'min'  => '10:00',
				'max'  => '14:00',
			),
			ScheduleEditor::parse( '2026-12-02', '10:00', '14:00', '2026-12-02' )
		);
	}

	/**
	 * @dataProvider invalid_values
	 */
	public function test_rejects_unusable_values( string $date, string $min, string $max ): void {
		$this->assertNull( ScheduleEditor::parse( $date, $min, $max, '2026-12-01' ) );
	}

	public static function invalid_values(): array {
		return array(
			'past date'        => array( '2026-11-30', '10:00', '14:00' ),
			'impossible date'  => array( '2027-02-30', '10:00', '14:00' ),
			'bad date format'  => array( '02.12.2026', '10:00', '14:00' ),
			'missing time'     => array( '2026-12-02', '', '14:00' ),
			'bad time'         => array( '2026-12-02', '25:00', '26:00' ),
			'end before start' => array( '2026-12-02', '14:00', '10:00' ),
		);
	}
}

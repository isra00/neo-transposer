<?php

namespace Tests\Integration;

use Codeception\Attribute\DataProvider;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use NeoTransposer\Domain\Entity\User;
use NeoTransposer\Domain\ValueObject\NotesRange;

final class ReceiveFeedbackTest extends TestCase
{
    use DatabaseTransactions;

    public function test_feedback_without_pc_status_is_recorded_with_null_status(): void
    {
        $idUser = DB::table('user')->insertGetId([
            'email'        => 'receive-feedback-test@example.com',
            'lowest_note'  => 'A1',
            'highest_note' => 'E3',
            'id_book'      => 2,
        ]);
        $idSong = DB::table('song')->value('id_song');

        // The view sends pc_status="" for songs without a status, which Laravel turns into null.
        $this->withSession(['user' => new User('receive-feedback-test@example.com', $idUser, new NotesRange('A1', 'E3'), 2)])
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->post('/feedback', ['id_song' => $idSong, 'worked' => 1, 'pc_status' => ''])
            ->assertOk();

        $this->assertDatabaseHas('transposition_feedback', [
            'id_user' => $idUser, 'id_song' => $idSong, 'worked' => 1, 'pc_status' => null,
        ]);
    }

    public function test_feedback_for_unknown_song_is_rejected(): void
    {
        $this->withSession(['user' => new User('a@example.com', 999999, new NotesRange('A1', 'E3'), 2)])
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->post('/feedback', ['id_song' => 4294967295, 'worked' => 1])
            ->assertStatus(400);

        $this->assertDatabaseMissing('transposition_feedback', ['id_user' => 999999]);
    }

    public function test_feedback_from_user_without_voice_range_is_rejected(): void
    {
        $idSong = DB::table('song')->value('id_song');

        $this->withSession(['user' => new User('a@example.com', 999999, new NotesRange(), 2)])
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->post('/feedback', ['id_song' => $idSong, 'worked' => 1])
            ->assertStatus(400);

        $this->assertDatabaseMissing('transposition_feedback', ['id_user' => 999999]);
    }

    #[DataProvider('invalidValues')]
    public function test_feedback_with_an_invalid_value_is_rejected(string $field, mixed $value): void
    {
        $idSong = DB::table('song')->value('id_song');

        $this->withSession(['user' => new User('a@example.com', 999999, new NotesRange('A1', 'E3'), 2)])
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->post('/feedback', [...['id_song' => $idSong, 'worked' => 1], $field => $value])
            ->assertStatus(400);

        $this->assertDatabaseMissing('transposition_feedback', ['id_user' => 999999]);
    }

    public static function invalidValues(): array
    {
        return [
            'id_song as array'           => ['id_song', [1]],
            'worked not boolean'         => ['worked', 'maybe'],
            'unknown pc_status'          => ['pc_status', 'foo'],
            'unknown transposition'      => ['transposition', str_repeat('x', 30)],
            'transposition as array'     => ['transposition', ['centered1']],
            'deviation out of range'     => ['deviation', 1000],
            'score rate not a number'    => ['centered_score_rate', 'abc'],
            'score rate out of range'    => ['centered_score_rate', '1e999'],
        ];
    }

    public function test_detailed_feedback_as_sent_by_the_song_page_is_recorded(): void
    {
        $idUser = DB::table('user')->insertGetId([
            'email'        => 'detailed-feedback-test@example.com',
            'lowest_note'  => 'A1',
            'highest_note' => 'E3',
            'id_book'      => 2,
        ]);
        $idSong = DB::table('song')->value('id_song');

        $this->withSession(['user' => new User('detailed-feedback-test@example.com', $idUser, new NotesRange('A1', 'E3'), 2)])
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->post('/feedback', [
                'id_song' => (string) $idSong, 'worked' => '1', 'transposition' => 'peopleCompatible',
                'pc_status' => 'adjusted_well', 'deviation' => '-2', 'centered_score_rate' => '1.25',
            ])
            ->assertOk();

        $this->assertDatabaseHas('transposition_feedback', [
            'id_user' => $idUser, 'id_song' => $idSong, 'transposition' => 'peopleCompatible', 'deviation_from_center' => -2,
        ]);
    }
}

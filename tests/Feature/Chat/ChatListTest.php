<?php

namespace Tests\Feature\Chat;

use App\Events\ChatCreated;
use App\Models\Admin;
use App\Models\Chat;
use App\Models\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TenantTestCase;

/**
 * The chat list (`GET /api/chats`) as an administrator sees it, and the
 * `ChatCreated` event that puts a new conversation in it without a reload.
 *
 * Until 2026-12-15 the list carried no last message, no unread count and no
 * participant count (Chats::toDto() hard-coded null/0/0), so after any reload
 * every conversation read "no messages" with no badge; a group was named
 * after one of its members; and a soft-deleted partner made the whole list
 * answer 500.
 */
class ChatListTest extends TenantTestCase
{
    private Admin $me;

    private Admin $colleague;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsTenant();

        $this->me = Admin::factory()->create(['name' => 'Ana Admin', 'is_active' => true]);
        $this->colleague = Admin::factory()->create(['name' => 'Bruno Colleague', 'is_active' => true]);
    }

    private function chatBetween(string $type, array $admins, ?string $name = null): Chat
    {
        $chat = Chat::create(['type' => $type, 'name' => $name, 'created_by' => $admins[0]->id]);

        foreach ($admins as $admin) {
            DB::table('chat_user')->insert([
                'chat_id' => $chat->id,
                'user_id' => $admin->id,
                'user_type' => 'admin',
                'is_active' => true,
                'joined_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $chat;
    }

    private function message(Chat $chat, Admin $from, string $content, string $at): Message
    {
        $message = Message::create([
            'chat_id' => $chat->id,
            'sender_id' => $from->id,
            'sender_type' => 'admin',
            'content' => $content,
            'message_type' => 'text',
            'is_read' => false,
        ]);
        $message->forceFill(['created_at' => $at])->save();

        return $message;
    }

    private function listAs(Admin $admin): array
    {
        $token = $admin->createToken('test')->plainTextToken;

        return $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chats')
            ->assertOk()
            ->json('chats');
    }

    public function test_the_list_carries_the_last_message_and_what_i_have_not_read(): void
    {
        $chat = $this->chatBetween('private', [$this->me, $this->colleague]);
        $this->message($chat, $this->colleague, 'first', '2026-12-15 09:00:00');
        $this->message($chat, $this->me, 'my reply', '2026-12-15 09:01:00');
        $this->message($chat, $this->colleague, 'latest', '2026-12-15 09:02:00');

        [$row] = $this->listAs($this->me);

        $this->assertSame('Bruno Colleague', $row['name']);
        $this->assertSame('latest', $row['last_message']['content']);
        $this->assertSame('admin', $row['last_message']['sender_type']);
        $this->assertSame($this->colleague->id, $row['last_message']['sender_id']);
        // My own message never counts as unread for me.
        $this->assertSame(2, $row['unread_count']);
        $this->assertSame(2, $row['participants_count']);
    }

    public function test_reading_the_chat_clears_its_count_in_the_list(): void
    {
        $chat = $this->chatBetween('private', [$this->me, $this->colleague]);
        $this->message($chat, $this->colleague, 'hello', '2026-12-15 09:00:00');

        $token = $this->me->createToken('test')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson("/api/chat/{$chat->id}/read")
            ->assertOk();

        $this->assertSame(0, $this->listAs($this->me)[0]['unread_count']);
    }

    public function test_a_group_is_listed_under_its_own_name(): void
    {
        $third = Admin::factory()->create(['is_active' => true]);
        $this->chatBetween('group', [$this->me, $this->colleague, $third], 'Front desk');

        [$row] = $this->listAs($this->me);

        $this->assertSame('Front desk', $row['name']);
        $this->assertSame(3, $row['participants_count']);
    }

    public function test_the_most_recent_conversation_comes_first(): void
    {
        $older = $this->chatBetween('private', [$this->me, $this->colleague]);
        $newer = $this->chatBetween('group', [$this->me, $this->colleague], 'Kitchen');
        // The chat rows themselves say the opposite: only the messages decide.
        $older->forceFill(['updated_at' => '2026-12-01 10:00:00'])->saveQuietly();
        $newer->forceFill(['updated_at' => '2026-12-10 10:00:00'])->saveQuietly();
        $this->message($newer, $this->colleague, 'yesterday', '2026-12-14 10:00:00');
        $this->message($older, $this->colleague, 'today', '2026-12-15 10:00:00');

        $ids = array_column($this->listAs($this->me), 'id');

        $this->assertSame([$older->id, $newer->id], $ids);
    }

    public function test_a_deleted_colleague_does_not_break_the_list(): void
    {
        $chat = $this->chatBetween('private', [$this->me, $this->colleague]);
        $this->message($chat, $this->colleague, 'before leaving', '2026-12-15 09:00:00');
        $this->colleague->delete();

        $rows = $this->listAs($this->me);

        $this->assertCount(1, $rows);
        $this->assertSame('before leaving', $rows[0]['last_message']['content']);
    }

    public function test_creating_a_group_tells_everyone_but_its_creator(): void
    {
        Event::fake([ChatCreated::class]);
        $third = Admin::factory()->create(['is_active' => true]);

        $token = $this->me->createToken('test')->plainTextToken;
        $chatId = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/chat/create-group', [
                'name' => 'Front desk',
                'participants' => [
                    ['user_id' => $this->colleague->id, 'user_type' => 'admin'],
                    ['user_id' => $third->id, 'user_type' => 'admin'],
                ],
            ])
            ->assertCreated()
            ->json('data.id');

        Event::assertDispatched(ChatCreated::class, function (ChatCreated $event) use ($chatId, $third) {
            $channels = array_map(fn ($c) => $c->name, $event->broadcastOn());
            sort($channels);
            $expected = ["private-user.admin.{$this->colleague->id}", "private-user.admin.{$third->id}"];
            sort($expected);

            return $event->chatId === $chatId && $channels === $expected;
        });
    }

    public function test_adding_someone_to_a_group_tells_only_them(): void
    {
        Event::fake([ChatCreated::class]);
        $chat = $this->chatBetween('group', [$this->me, $this->colleague], 'Front desk');
        $newcomer = Admin::factory()->create(['is_active' => true]);

        $token = $this->me->createToken('test')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson("/api/chat/{$chat->id}/participants", [
                'user_id' => $newcomer->id,
                'user_type' => 'admin',
            ])
            ->assertOk();

        Event::assertDispatched(ChatCreated::class, function (ChatCreated $event) use ($chat, $newcomer) {
            return $event->chatId === $chat->id
                && array_map(fn ($c) => $c->name, $event->broadcastOn()) === ["private-user.admin.{$newcomer->id}"];
        });
    }

    public function test_the_event_resolves_its_channels_before_it_is_queued(): void
    {
        // broadcastOn() runs in a queued job, outside the tenant connection;
        // the event must never query there (see ResolvesChatParticipantChannels).
        $event = new ChatCreated('chat-1', 'group', [
            \App\Domain\Entities\ChatUserFactory::createFromModel($this->colleague),
        ]);

        DB::connection('tenant')->enableQueryLog();
        $channels = $event->broadcastOn();

        $this->assertSame([], DB::connection('tenant')->getQueryLog());
        $this->assertSame(["private-user.admin.{$this->colleague->id}"], array_map(fn ($c) => $c->name, $channels));
        $this->assertSame(['chat_id' => 'chat-1', 'type' => 'group'], $event->broadcastWith());
    }
}

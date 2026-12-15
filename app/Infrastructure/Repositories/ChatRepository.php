<?php

namespace App\Infrastructure\Repositories;

use App\Domain\Entities\Chat;
use App\Domain\Entities\ChatLastMessage;
use App\Domain\Entities\ChatUser;
use App\Domain\Repositories\ChatRepositoryInterface;
use App\Models\Chat as ChatModel;
use App\Models\Message as MessageModel;
use Illuminate\Support\Facades\DB;

class ChatRepository implements ChatRepositoryInterface
{
    public function findOrCreatePrivateChat(ChatUser $sender, ChatUser $reciever): Chat
    {

        $chatModel = ChatModel::findOrCreatePrivateChat($sender, $reciever);
        // Built for the person who asked (the sender), so it carries the OTHER
        // person's name. It used to be built for $reciever, which handed the
        // creator a chat named after themselves until the next reload.
        return $chatModel->toEntityFromReciever($sender);
    }

    public function createNewPrivateChat(ChatUser $sender, ChatUser $reciever): Chat
    {
        $chatModel = ChatModel::createPrivateChat($sender, $reciever);
        return $chatModel->toEntityFromReciever($sender);
    }

    public function findById(string $id): ?Chat
    {
        $chatModel = ChatModel::find($id);
        if (!$chatModel) {
            return null;
        }
        return $chatModel->toEntity();
    }

    /**
     * Gets the list of chats for a user with pagination
     * 
     * @param ChatUser $user The user to get chats for
     * @param int $page Page number (default: 1)
     * @param int $perPage Items per page (default: 20)
     * @return \App\Domain\Entities\Chats Returns a domain entity containing:
     *   - chats: array<\App\Domain\Entities\Chat> List of chat entities
     *   - pagination information embedded in the entity
     * 
     * @throws \App\Domain\Exceptions\ChatNotFoundException When no chats are found
     * @throws \App\Domain\Exceptions\InvalidPaginationException When pagination parameters are invalid
     * 
     * @example
     * $chats = $repository->getUserChats($user, 1, 20);
     * $chatsList = $chats->chats; // Chat[]
     * $total = $chats->getTotal(); // int
     * $dto = $chats->toDto(); // ChatListResponseDto for API
     */
    public function getUserChats(ChatUser $user, int $page = 1, int $perPage = 20): \App\Domain\Entities\Chats
    {
        // Chat::users() always joins against the User::class table
        // regardless of the pivot's user_type (same footgun as
        // hasAssistant() had) - an admin or assistant participant's
        // user_id never matches a users row, so whereHas('users', ...)
        // silently excluded every chat for any admin/assistant querying
        // their own list. A direct chat_id IN (...) subquery against
        // chat_user, same pattern Chat::findOrCreatePrivateChat() already
        // uses, works for every participant type.
        $paginator = ChatModel::whereIn('id', function ($query) use ($user) {
            $query->select('chat_id')->from('chat_user')
                ->where('user_id', $user->getId())
                ->where('user_type', $user->getType())
                ->where('is_active', true);
        })
        // Laravel limits an eager load per parent (a window function), so
        // this is each chat's newest message, not one message overall.
        // reorder(): Chat::messages() sorts oldest first on its own, and
        // latest() after it would only break ties.
        ->with(['messages' => function ($query) {
            $query->reorder()->latest()->orderByDesc('id')->limit(1);
        }])
        // Newest activity first: the latest message, or the chat's creation
        // for one with no message yet. chats.updated_at is not it — sending
        // a message never touches the chat row.
        ->orderByRaw('COALESCE((SELECT MAX(m.created_at) FROM messages m WHERE m.chat_id = chats.id AND m.deleted_at IS NULL), chats.created_at) DESC')
        ->orderBy('id')
        ->paginate($perPage, ['*'], 'page', $page);

        $chats = $paginator->items();
        $summaries = $this->listSummaries($chats, $user);

        $chatEntities = array_map(function ($chatModel) use ($user, $summaries) {
            [$lastMessage, $unread, $participants] = $summaries[$chatModel->id];

            return $chatModel->toEntityFromReciever($user)
                ->withListSummary($lastMessage, $unread, $participants);
        }, $chats);

        return new \App\Domain\Entities\Chats(
            chats: $chatEntities,
            currentPage: $paginator->currentPage(),
            perPage: $paginator->perPage(),
            total: $paginator->total(),
            lastPage: $paginator->lastPage(),
            from: $paginator->firstItem(),
            to: $paginator->lastItem()
        );
    }

    /**
     * What each row of the list shows beside the name, for one page of chats
     * (their newest message already eager-loaded) and in two more queries
     * whatever the page size.
     *
     * Unread follows the same rule as `GET /chat/{id}/unread-count`: messages
     * from anyone else not yet marked read. Note `messages.is_read` is one
     * flag per message, not per reader, so in a group the first person to
     * read clears it for everyone — a limitation of the model, kept here so
     * the list and the per-chat count never disagree.
     *
     * @param  array<int, ChatModel>  $chats
     * @return array<string, array{0: ?ChatLastMessage, 1: int, 2: int}>
     */
    private function listSummaries(array $chats, ChatUser $viewer): array
    {
        $chatIds = array_map(fn (ChatModel $chat) => $chat->id, $chats);
        if ($chatIds === []) {
            return [];
        }

        $participants = DB::table('chat_user')
            ->whereIn('chat_id', $chatIds)
            ->get(['chat_id', 'user_id', 'user_type', 'is_active']);

        // A sender's type comes from chat_user (the source of truth), keyed
        // by chat and id; inactive rows too, for someone who has since left.
        $senderTypes = [];
        $activeCounts = array_fill_keys($chatIds, 0);
        foreach ($participants as $row) {
            $senderTypes[$row->chat_id.'|'.$row->user_id] = $row->user_type;
            if ($row->is_active) {
                $activeCounts[$row->chat_id]++;
            }
        }

        $unread = MessageModel::query()
            ->whereIn('chat_id', $chatIds)
            ->where('sender_id', '!=', $viewer->getId())
            ->where('is_read', false)
            ->groupBy('chat_id')
            ->selectRaw('chat_id, COUNT(*) AS aggregate')
            ->pluck('aggregate', 'chat_id');

        $summaries = [];
        foreach ($chats as $chat) {
            $chatId = $chat->id;
            $message = $chat->messages->first();
            $summaries[$chatId] = [
                $message ? new ChatLastMessage(
                    id: $message->id,
                    content: $message->content,
                    senderId: $message->sender_id,
                    senderType: $senderTypes[$chatId.'|'.$message->sender_id] ?? (string) $message->sender_type,
                    createdAt: $message->created_at,
                ) : null,
                (int) ($unread[$chatId] ?? 0),
                $activeCounts[$chatId],
            ];
        }

        return $summaries;
    }

    public function createGroupChat(string $name, string $description, ChatUser $createdBy): Chat
    {
        $chatModel = ChatModel::create([
            'name' => $name,
            'type' => 'group',
            'description' => $description,
            'created_by' => $createdBy->getId(),
        ]);

        return new Chat(
            id: $chatModel->id,
            name: $chatModel->name,
            type: $chatModel->type,
            description: $chatModel->description,
            createdBy: $chatModel->created_by,
            createdByType: $chatModel->created_by_type,
            createdAt: $chatModel->created_at,
            updatedAt: $chatModel->updated_at
        );
    }

    public function addParticipantToChat(string $chatId, ChatUser $user): void
    {
        $chatModel = ChatModel::find($chatId);
        if ($chatModel) {
            $chatModel->addParticipant($user);
        }
    }

    public function removeParticipantFromChat(string $chatId, ChatUser $user): void
    {
        $chatModel = ChatModel::find($chatId);
        if ($chatModel) {
            $chatModel->removeParticipant($user);
        }
    }

    public function markChatAsReadForUser(string $chatId, ChatUser $user): void
    {
        $chatModel = ChatModel::find($chatId);
        if ($chatModel) {
            $chatModel->markAsReadForChatUser($user);
        }
    }

    public function getUnreadCount(ChatUser $user): int
    {
        // Same whereIn(chat_user) fix as getUserChats() above - whereHas('users', ...)
        // silently excluded every admin/assistant participant.
        return ChatModel::whereIn('id', function ($query) use ($user) {
            $query->select('chat_id')->from('chat_user')
                ->where('user_id', $user->getId())
                ->where('user_type', $user->getType())
                ->where('is_active', true);
        })
        ->whereHas('messages', function ($query) use ($user) {
            $query->where('sender_id', '!=', $user->getId())->where('is_read', false);
        })
        ->count();
    }

    public function hasParticipant(string $chatId, ChatUser $user): bool
    {
        $chatModel = ChatModel::find($chatId);
        if (!$chatModel) {
            return false;
        }

        return $chatModel->hasParticipant($user);
    }

    public function hasAssistant(string $chatId): bool
    {
        // Chat::users() always joins against the User::class table
        // regardless of the pivot's user_type (see its own docblock
        // warning) - an assistant participant's user_id never matches a
        // users row, so whereHas('users', ...) silently finds nothing for
        // every assistant chat. Chat::assistants() is the relation that
        // actually joins against Assistant::class.
        return ChatModel::where('id', $chatId)
            ->whereHas('assistants', function ($query) {
                // Explicit qualified column, not wherePivot() - inside a
                // whereHas() closure the builder doesn't reliably carry the
                // BelongsToMany relation's pivot-alias macro, and
                // wherePivot() silently mis-resolves into invalid SQL
                // ("pivot = is_active") instead of erroring loudly.
                $query->where('chat_user.is_active', true);
            })
            ->exists();
    }
} 
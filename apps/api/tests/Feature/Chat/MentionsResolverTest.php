<?php

declare(strict_types=1);

namespace Tests\Feature\Chat;

use App\Domain\Chat\Services\MentionsResolver;
use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Social\Models\Block;
use App\Domain\Social\Models\Friendship;
use App\Domain\Social\Models\PlayerProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\SocialTestHelpers;
use Tests\TestCase;

final class MentionsResolverTest extends TestCase
{
    use RefreshDatabase;
    use SocialTestHelpers;

    private function resolver(): MentionsResolver
    {
        return new MentionsResolver();
    }

    public function test_resolves_simple_mention(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');

        $res = $this->resolver()->resolve('hey @bob are you online?', $alice->id);
        $this->assertCount(1, $res);
        $this->assertSame($bob->id, $res[0]['user_id']);
        $this->assertSame('bob', $res[0]['username']);
    }

    public function test_unknown_username_does_not_resolve(): void
    {
        $alice = $this->makeUser('alice');
        $this->assertSame([], $this->resolver()->resolve('hola @ghost cuando?', $alice->id));
    }

    public function test_blocked_in_either_direction_does_not_resolve(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');
        Block::create(['blocker_id' => $bob->id, 'blocked_id' => $alice->id]);

        // Igual que si bob no existiera -> anti enumeracion.
        $this->assertSame([], $this->resolver()->resolve('yo @bob', $alice->id));
    }

    public function test_private_profile_does_not_resolve_for_non_friend(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');
        PlayerProfile::where('user_id', $bob->id)->update(['is_private' => true]);

        $this->assertSame([], $this->resolver()->resolve('hola @bob', $alice->id));
    }

    public function test_private_profile_resolves_for_friend(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');
        PlayerProfile::where('user_id', $bob->id)->update(['is_private' => true]);

        // Alice y Bob son amigos aceptados.
        [$a, $b] = Friendship::orderedPair($alice->id, $bob->id);
        Friendship::create([
            'user_a_id' => $a,
            'user_b_id' => $b,
            'requested_by' => $alice->id,
            'status' => 'accepted',
            'accepted_at' => Carbon::now('UTC'),
        ]);

        $res = $this->resolver()->resolve('ey @bob', $alice->id);
        $this->assertCount(1, $res);
    }

    public function test_suspended_user_does_not_resolve(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob', ['status' => UserStatus::Suspended]);

        $this->assertSame([], $this->resolver()->resolve('hey @bob', $alice->id));
    }

    public function test_max_5_mentions_resolved(): void
    {
        $sender = $this->makeUser('sender');
        foreach (['usr1', 'usr2', 'usr3', 'usr4', 'usr5', 'usr6', 'usr7'] as $name) {
            $this->makeUser($name);
        }

        $body = 'ping @usr1 @usr2 @usr3 @usr4 @usr5 @usr6 @usr7';
        $res = $this->resolver()->resolve($body, $sender->id);
        $this->assertCount(5, $res);
        $this->assertSame(['usr1', 'usr2', 'usr3', 'usr4', 'usr5'], array_column($res, 'username'));
    }

    public function test_duplicate_mention_counted_once(): void
    {
        $sender = $this->makeUser('sender');
        $this->makeUser('bob');

        $res = $this->resolver()->resolve('@bob @bob @bob', $sender->id);
        $this->assertCount(1, $res);
    }
}

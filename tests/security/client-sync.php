<?php
// SQLite memory, synthetic accounts, no external requests.
define('SECURITY_SUITE_DEFER_SUMMARY', true);
require __DIR__ . '/authorization.php';

use App\Http\Controllers\V1\User\TicketController;
use App\Http\Middleware\User as UserAuth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\HttpException;

$schema->table('v2_ticket', function ($t) {
    $t->integer('reply_status')->default(0);
    $t->string('subject')->nullable();
});
function fetchUserTickets(string $jwt, array $query) {
    $request = Request::create('/fixture', 'GET', $query, [], [], ['HTTP_AUTHORIZATION' => $jwt]);
    $response = (new UserAuth())->handle($request, fn($req) => (new TicketController())->fetch($req));
    return json_decode($response->getContent(), true, 32, JSON_THROW_ON_ERROR);
}
testCase('ticket_summary_matches_full_list_and_excludes_other_users_and_text', function () use ($db) {
    $owner = fixtureUser();
    $other = fixtureUser();
    $jwt = loginFixture($owner);
    $summary = ['summary' => '1', 'user_id' => $other->id, 'user' => ['id' => $other->id]];
    $empty = fetchUserTickets($jwt, $summary);
    expectTrue($empty['data'] === [] && $empty['summary'] === true && strlen($empty['revision']) === 64);
    $row = ['status'=>0, 'reply_status'=>1, 'subject'=>'private', 'created_at'=>1600000100, 'updated_at'=>1600000200];
    $db->table('v2_ticket')->insert(['user_id' => $other->id] + $row);
    expectTrue(fetchUserTickets($jwt, $summary) === $empty);
    $id = $db->table('v2_ticket')->insertGetId(['user_id' => $owner->id] + $row);
    $open = fetchUserTickets($jwt, $summary);
    expectTrue($open['data'] === [['id'=>$id, 'status'=>0, 'reply_status'=>1, 'updated_at'=>1600000200, 'created_at'=>1600000100]]);
    $closed = $db->table('v2_ticket')->insertGetId(['user_id'=>$owner->id, 'status'=>1] + $row);
    $poll = fetchUserTickets($jwt, $summary);
    expectTrue($poll['revision'] !== $open['revision'] && $poll['data'] === $open['data']);
    $legacy = fetchUserTickets($jwt, []);
    $full = fetchUserTickets($jwt, ['revision'=>'1']);
    expectTrue(array_keys($legacy) === ['data'] && count($legacy['data']) === 2);
    expectTrue($full['data'] === $legacy['data'] && $full['revision'] === $poll['revision']);
    expectTrue(strlen(json_encode($poll)) < strlen(json_encode($full)));
    $db->table('v2_ticket')->where('id', $id)->update(['reply_status'=>0]);
    $answered = fetchUserTickets($jwt, $summary);
    expectTrue($answered['revision'] !== $poll['revision'] && $answered['data'][0]['reply_status'] === 0);
    $db->table('v2_ticket')->where('id', $id)->update(['updated_at'=>1600000210, 'reply_status'=>1]);
    $new = fetchUserTickets($jwt, $summary);
    expectTrue($new['revision'] !== $poll['revision'] && $new['data'][0]['updated_at'] === 1600000210);
    $db->table('v2_ticket')->where('id', $id)->update(['status'=>1]);
    $done = fetchUserTickets($jwt, $summary);
    expectTrue($done['data'] === [] && $done['revision'] !== $new['revision']);
});

testCase('only_rejected_session_is_marked_expired', function () {
    try { fetchUserTickets('invalid', []); }
    catch (HttpException $e) {
        expectTrue($e->getStatusCode() === 403 && $e->getHeaders()['X-Panel-Session'] === 'expired');
        return;
    }
    throw new RuntimeException('Did not reject invalid session');
});
testCase('unavailable_cache_does_not_signal_expiry_or_grant_access', function () {
    $jwt = loginFixture(fixtureUser());
    $original = Cache::getFacadeRoot();
    Cache::swap(new class {
        public function get($key, $default = null) { throw new RuntimeException('cache unavailable'); }
    });
    try { fetchUserTickets($jwt, []); }
    catch (HttpException $e) {
        expectTrue($e->getStatusCode() === 503 && !isset($e->getHeaders()['X-Panel-Session']));
        return;
    } finally { Cache::swap($original); }
    throw new RuntimeException('Lookup failure must not grant access');
});

$failed = array_filter($checks, fn($row) => !$row['passed']);
echo json_encode(['total'=>count($checks), 'passed'=>count($checks)-count($failed), 'failed'=>$failed], JSON_THROW_ON_ERROR), "\n";
exit($failed ? 1 : 0);

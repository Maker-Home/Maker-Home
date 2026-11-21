<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Models\Courses\Course;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Services\Documents\AttachedDocuments;
use App\Services\Documents\DocumentBook;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Documents\DocumentWriting;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * What the browser spec of putting a course's documents in order builds with (docs/codingStandards.md,
 * Browser tests; docs/design.md CNT-7), through the production services as an operation would: an admin who
 * signs in with a password and an authenticator app and holds a role of their own that manages events, and
 * so courses, and views messages, and so reads every document; and a course carrying two documents, in
 * order, each titled with the caller's own word.
 *
 * The caller sets who is acting, as with {@see PersonFixture}.
 */
final readonly class AdminCourseDocumentsScreensFixture
{
    /**
     * @param  SignInPagesFixture  $signIns  Makes a person who signs in with a password.
     * @param  SecondFactorPagesFixture  $secondFactors  Sets their authenticator app up.
     * @param  RoleService  $roles  Makes the admin's role.
     * @param  RoleGrantService  $grants  Gives it.
     * @param  CourseFixture  $courses  Makes the course.
     * @param  DocumentBook  $documents  Makes its documents.
     * @param  AttachedDocuments  $attached  Sets the course's list of documents.
     * @param  ConnectionResolverInterface  $connections  The transaction the documents are made and set in. Its default connection is asked at each call.
     */
    public function __construct(
        private SignInPagesFixture $signIns,
        private SecondFactorPagesFixture $secondFactors,
        private RoleService $roles,
        private RoleGrantService $grants,
        private CourseFixture $courses,
        private DocumentBook $documents,
        private AttachedDocuments $attached,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * An admin, for the spec courseDocumentsOrder, who manages events, courses among them, views messages,
     * documents among them, and nothing else. The app's secret and the recovery codes are answered so a
     * spec can give the second factor.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string, role: Role, authenticatorSecret: string, recoveryCodes: list<string>}
     *
     * @throws \LogicException When the role cannot be given, which only a broken install can cause.
     */
    public function admin(string $password): array
    {
        $signIn = $this->signIns->withPassword($password);
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = match ($area) {
                Area::Events => Level::Manage,
                Area::Messages => Level::View,
                default => Level::None,
            };
        }
        $role = $this->roles->create(new RoleDefinition('Course documents screens '.$signIn['person']->public_id, new AreaLevels($levels), []));
        if ($this->grants->give($signIn['person'], $role, null, ActedBy::system()) instanceof Refusal) {
            throw new \LogicException('A new role is given to a new person.');
        }
        $app = $this->secondFactors->authenticatorFor($signIn['person']);

        return ['person' => $signIn['person'], 'address' => $signIn['address'], 'role' => $role, 'authenticatorSecret' => $app['secret'], 'recoveryCodes' => $app['recoveryCodes']];
    }

    /**
     * A course, for the spec courseDocumentsOrder, named with the caller's word, carrying two documents for
     * everyone, "{word} rules" and then "{word} handout", neither title the start of the other.
     *
     * @param  string  $word  The caller's own word.
     * @return array{course: Course, titles: list<string>} The course and its documents' titles, in its order.
     *
     * @throws \LogicException When the documents are refused, which only a broken install can cause.
     */
    public function course(string $word): array
    {
        $course = $this->courses->forMembers(stem: "{$word} course");
        $titles = ["{$word} rules", "{$word} handout"];
        $this->connections->connection()->transaction(function () use ($course, $titles): void {
            $documents = array_map(fn (string $title): Document => self::accepted($this->documents->create(new DocumentWriting($title, "# {$title}\n\nA sample page.\n"), null, false, ActedBy::system())), $titles);
            if ($this->attached->setOnCourse($course, $documents) instanceof Refusal) {
                throw new \LogicException('The course\'s documents were refused.');
            }
        });

        return ['course' => $course, 'titles' => $titles];
    }

    /**
     * A document the documents made.
     *
     * @param  Document|Refusal  $answer  What they answered.
     *
     * @throws \LogicException When they refused it.
     */
    private static function accepted(Document|Refusal $answer): Document
    {
        return $answer instanceof Refusal ? throw new \LogicException("A document was refused: {$answer->devMessage}") : $answer;
    }
}

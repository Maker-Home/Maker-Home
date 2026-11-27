<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Documents\CarriedDocuments;
use App\Http\Controllers\Admin\Events\EventAccessChoices;
use App\Http\Controllers\Admin\InstructorPay\InstructorPayGroup;
use App\Http\Controllers\Admin\Store\ListedItemsChoice;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Events\EditableFieldChoices;
use App\Services\Admin\Events\EventChoices;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/courses/{courseId}/edit`: the form that changes a course's name, description and defaults
 * (docs/design.md EVT-1, EVT-5), its own page, which the course's page opens in a modal. It is drawn from
 * readCourse, with each field's text kept beside it so that only what is typed otherwise is sent
 * ({@see CourseInput::toChange()}). Its prices are typed in the organization's currency. After the
 * fields stands its picture ({@see CoursePictureInput}): the one it has, the field that sets another, and
 * the tick that removes it. After its prices it asks the tax class of the seat and of the materials fee
 * of every class of it ({@see CourseTaxClasses}), chosen as the course has them, and it carries the
 * course's version tag as this view read it ({@see RecordTags}), which the save sends back. Its group
 * Documents ticks the documents it carries, in their order, among every document not deleted that the
 * person may read ({@see CarriedDocuments}, CNT-7, listDocuments): a person finds them on each class of it
 * and on their registration, and each that must be signed is asked of them at check-in, in this order.
 * Its group Store items ticks the items it lists, in their order, among every item ({@see ListedItemsChoice},
 * EVT-45), drawn disabled with the kit's sentence for a person who may not read every item.
 * After its documents and its picture stands the group Instructor pay ({@see InstructorPayGroup}, INS-3),
 * where readCourse gives the arrangement. Its own fields, its documents and its picture are drawn disabled
 * with the kit's sentence for a person who may not manage courses, and the group Instructor pay for one who
 * may not set the pay, so each opens the form for what they may change. After a later call of the save was
 * refused, the form says that the other changes were saved ({@see SeveralCallSave}).
 * It opens only for a person whose role reads every course ({@see AdminAnswers::unlessRoleGives()}).
 */
final readonly class ShowEditCourse
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  OrganizationTime  $organization  The organization's currency.
     * @param  Factory  $views  Blade.
     * @param  EventChoices  $choices  The categories and the certifications to tick, and the roster types to choose among.
     * @param  CurrentPerson  $access  Whether the person may call `changeCertification`, whose permission the server asks of what the course grants, and may change or make the course, and so choose its roster type.
     * @param  EventAccessChoices  $accessChoices  The areas and tools a class's registrations may open.
     * @param  EditableFieldChoices  $editableFields  The fields its instructors can be let edit.
     * @param  AdminFeedback  $feedback  Whether the other changes were saved before a later call was refused.
     * @param  CourseTaxClasses  $taxClasses  The tax classes the lines of every class of it are offered.
     * @param  CarriedDocuments  $documents  The documents it may carry, for its group Documents.
     * @param  InstructorPayGroup  $pay  Its group Instructor pay.
     * @param  ListedItemsChoice  $items  The Store items it may list, for its group Store items.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private OrganizationTime $organization,
        private Factory $views,
        private EventChoices $choices,
        private CurrentPerson $access,
        private EventAccessChoices $accessChoices,
        private EditableFieldChoices $editableFields,
        private AdminFeedback $feedback,
        private CourseTaxClasses $taxClasses,
        private CarriedDocuments $documents,
        private InstructorPayGroup $pay,
        private ListedItemsChoice $items,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $courseId  The course's id, from the path.
     */
    public function __invoke(Request $request, string $courseId): Response
    {
        $unopened = $this->pages->unlessRoleGives('readCourse', 'Edit the course');
        if ($unopened !== null) {
            return $unopened;
        }
        $course = $this->api->readCourse($courseId);
        if ($course instanceof Refusal) {
            return $this->pages->refusedPage($course, 'readCourse', 'Edit the course');
        }

        return new Response($this->views->make('admin.courses.edit', [
            'course' => $course,
            'currency' => $this->organization->organization()->currency ?? '',
            'categories' => $this->choices->categories(),
            'certifications' => $this->access->mayCall('listCertifications') ? $this->choices->certifications() : null,
            'mayGrant' => $this->access->mayCall('changeCertification'),
            'rosterTypes' => $this->choices->rosterTypes(),
            'mayManage' => $this->access->mayCall('changeCourse'),
            'editableFields' => $this->editableFields->offered(),
            'accessChoices' => $this->accessChoices->around($course->access, $course->lengthSeconds),
            'othersSaved' => SeveralCallSave::othersSaved($this->feedback),
            'taxChoices' => $this->taxClasses->choices(),
            'documentRows' => $this->documents->rows($course->documents, $request),
            'documentsCarried' => CarriedDocuments::carried($course->documents),
            'itemRows' => $this->items->rows($course->itemIds, $request),
            'itemsListed' => ListedItemsChoice::listed($course->itemIds),
            'itemsWhyOff' => $this->items->mayChoose() ? null : NoPermission::WORDS,
            'pay' => $this->pay->ofCourse($course),
            'etag' => RecordTags::forForm($request, CreateCourse::FORM, $course->etag),
        ])->render());
    }
}

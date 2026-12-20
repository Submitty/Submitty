<?php

namespace app\models;

use app\libraries\Core;
use app\libraries\FileUtils;
use app\models\gradeable\Gradeable;

/**
 * Class Team
 *
 * @method string getId()
 * @method string[] getMemberUserIds()
 * @method string[] getInvitedUserIds()
 * @method User[] getMemberUsers()
 * @method User[] getInvitedUsers()
 * @method string getTeamName()
 */
class Team extends AbstractModel implements \JsonSerializable {
    /** @prop
     * @var string The id of this team of form "<unique number>_<creator user id>" */
    protected $id;
    /** @prop
     * @var string registration section (registration or rotating) of team creator */
    protected $registration_section;
    /** @prop
     * @var integer rotating section (registration or rotating) of team creator */
    protected $rotating_section;
    /** @prop
     * @var string[] containing user ids of team members */
    protected $member_user_ids;
    /** @prop
     * @var string[] containing user ids of those invited to the team */
    protected $invited_user_ids;
    /** @prop
     * @var User[] containing users of team members */
    protected $member_users;
    /** @prop
     * @var User[] containing users of those invited to the team */
    protected $invited_users;
    /** @prop
     * @var string containing comma-seperated list of team members */
    protected $member_list;
    /** @var array $assignment_settings */
    protected $assignment_settings;
    /** @var string $anon_id */
    protected $anon_id;
    /** @prop
     * @var string The name of the team */
    protected $team_name;
    /** @prop
     * @var number Maximum length of the team name */
    const MAX_TEAM_NAME_LENGTH = 30;
    /**
     * Team constructor.
     * @param Core  $core
     * @param array $details
     */
    public function __construct(Core $core, $details) {
        parent::__construct($core);

        $this->id = $details['team_id'];
        $this->registration_section = $details['registration_section'];
        $this->rotating_section = $details['rotating_section'];
        $this->member_user_ids = [];
        $this->invited_user_ids = [];
        $this->member_users = [];
        $this->invited_users = [];
        foreach ($details['users'] as $user_details) {
            //If we have user details, get user objects
            if (array_key_exists('user_id', $user_details)) {
                $user = new User($core, $user_details);
            }
            else {
                $user = null;
            }
            if ($user_details['state'] === 1) {
                $this->member_user_ids[] = $user_details['user_id'];
                if ($user !== null) {
                    $this->member_users[] = $user;
                }
            }
            elseif ($user_details['state'] === 0) {
                $this->invited_user_ids[] = $user_details['user_id'];
                if ($user !== null) {
                    $this->invited_users[] = $user;
                }
            }
        }
        $this->member_list = count($this->member_user_ids) === 0 ? "[empty team]" : implode(", ", $this->member_user_ids);
        $this->team_name = $details['team_name'];
    }

    /**
     * Gets the anonymous id of this team
     * TODO: this is to create symmetry with the User class, teams' anon ids are just their ids for now
     * @return string
     */
    public function getAnonId() {
        $team_id = $this->getId();
        $anon_map = $this->core->getQueries()->getTeamAnonId($team_id);
        $existing = $anon_map[$team_id] ?? null;
        if (!is_string($existing) || trim($existing) === '') {
            $alpha = "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ1234567890";
            $raw_anon_ids = $this->core->getQueries()->getAllAnonIds();
            $existing_anon_ids = [];
            foreach ($raw_anon_ids as $row) {
                if (is_array($row) && isset($row['anon_id']) && is_string($row['anon_id'])) {
                    $existing_anon_ids[$row['anon_id']] = true;
                }
                elseif (is_string($row)) {
                    $existing_anon_ids[$row] = true;
                }
            }
            $alpha_length = strlen($alpha) - 1;
            do {
                $random = "";
                for ($i = 0; $i < 15; $i++) {
                    // this throws an exception if there's no available source for generating
                    // random exists, but that shouldn't happen on our targeted endpoints (Ubuntu/Debian)
                    // so just ignore this fact
                    /** @noinspection PhpUnhandledExceptionInspection */
                    $random .= $alpha[random_int(0, $alpha_length)];
                }
            } while (isset($existing_anon_ids[$random]));
            $this->core->getQueries()->updateTeamAnonId($team_id, $random);
            $updated_map = $this->core->getQueries()->getTeamAnonId($team_id);
            $existing = $updated_map[$team_id] ?? null;
        }
        $this->anon_id = is_string($existing) && trim($existing) !== '' ? $existing : '';
        return $this->anon_id;
    }

    /**
     * Get registration section
     * @return integer
     */
    public function getRegistrationSection() {
        return $this->registration_section;
    }

    /**
     * Get rotating section
     * @return integer
     */
    public function getRotatingSection() {
        return $this->rotating_section;
    }

    /**
     * Get user ids of team members
     * @return string[]
     */
    public function getMembers() {
        return $this->member_user_ids;
    }

    /**
     * Get users of team, sorted by id
     * @return User[]
     */
    public function getMemberUsersSorted() {
        $ret = $this->member_users;
        usort($ret, function ($a, $b) {
            return strcmp($a->getId(), $b->getId());
        });
        return $ret;
    }

    /**
     * Get user ids of those invited to the team
     * @return string[]
     */
    public function getInvitations() {
        return $this->invited_user_ids;
    }

    /**
     * Get string list of team members
     * @return string
     */
    public function getMemberList() {
        return $this->member_list;
    }

    /**
     * Get number of users in team
     * @return integer
     */
    public function getSize() {
        return count($this->member_user_ids);
    }

    /**
     * Get the user id of the leader of the team
     * @return string|null
     */
    public function getLeaderId() {
        if (count($this->getMembers()) === 0) {
            return null;
        }
        return $this->getMembers()[0];
    }

    /**
     * Get whether or not a given user is on the team
     * @param string $user_id
     * @return bool
     */
    public function hasMember($user_id) {
        return in_array($user_id, $this->member_user_ids);
    }

    /**
     * Get whether or not a given user invited to the team
     * @param string $user_id
     * @return bool
     */
    public function sentInvite($user_id) {
        return in_array($user_id, $this->invited_user_ids);
    }

    /**
     * Gets the data from a team's user_assignment_settings.json file
     * @param Gradeable $gradeable
     * @return array
     */
    public function getAssignmentSettings(Gradeable $gradeable) {
        if ($this->assignment_settings === null) {
            $settings_file = FileUtils::joinPaths($this->core->getConfig()->getCoursePath(), "submissions", $gradeable->getId(), $this->getId(), "user_assignment_settings.json");
            $this->assignment_settings = FileUtils::readJsonFile($settings_file);
        }
        return $this->assignment_settings ?: ["team_history" => null];
    }

    /**
     * @return array{id: string, name: string, members: User[]}
     */
    public function jsonSerialize(): mixed {
        return [
            'id' => $this->getId(),
            'name' => $this->getTeamName(),
            'members' => $this->getMemberUsersSorted(),
        ];
    }
}

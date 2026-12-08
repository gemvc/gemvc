<?php

declare(strict_types=1);

namespace Gemvc\Http\Components;

use Gemvc\Helper\TypeChecker;
use Gemvc\Http\Response;

/**
 * List query allowlist filtering, sorting, and pagination trait for {@see \Gemvc\Http\Request}.
 *
 * Extracted from Request to follow Single Responsibility Principle with zero overhead.
 */
trait RequestListFilterTrait
{
    /**
     * you can use string,int,float,bool,array,json,email,date,integer,number,boolean,url,datetime,ip,ipv4,ipv6
     * @param array<string> $searchableGetValues
     * @example $this->request->filterable(['email'=>'email','name' => 'string'])
     * @return bool with response
     */
    public function filterable(array $searchableGetValues): bool
    {
        if (isset($this->get["filter_by"])) {
            $getFilterBy = $this->get["filter_by"];
            if (is_string($getFilterBy) && strlen($getFilterBy) > 0) {
                $split_where = explode(",", $getFilterBy);
                foreach ($split_where as $item_string) {
                    $inhalt = explode("=", $item_string);
                    if (count($inhalt) == 2) {
                        if (array_key_exists($inhalt[0], $searchableGetValues)) {
                            if (TypeChecker::check($searchableGetValues[$inhalt[0]], $inhalt[1])) {
                                $this->_arr_filterBy[$inhalt[0]] = $inhalt[1];
                            } else {
                                $this->error .= "invalid search value type for" . $inhalt[0] . " , accepted type is: " . $searchableGetValues[$inhalt[0]];
                                $this->response = Response::badRequest($this->error);
                                return false;
                            }
                        }
                    } else {
                        $this->error .= "invalid search value type for" . $inhalt[0] . " , accepted type is: " . $searchableGetValues[$inhalt[0]];
                        $this->response = Response::badRequest($this->error);
                        return false;
                    }
                }
            }
            if ($this->error) {
                $this->response = Response::badRequest($this->error);
                return false;
            }
        }
        return true;
    }

    /**
     * you can use string,int,float,bool,array,json,email,date,integer,number,boolean,url,datetime,ip,ipv4,ipv6
     * @param array<string> $filterableGetValues
     * @example $this->request->findable(['email'=>'email','name' => 'string'])
     * @return bool with response
     */
    public function findable(array $filterableGetValues): bool
    {
        if (isset($this->get["find_like"])) {
            $getFindLike = $this->get["find_like"];
            if (is_string($getFindLike) && strlen($getFindLike) > 0) {
                $split_where = explode(",", $getFindLike);
                foreach ($split_where as $item_string) {
                    $inhalt = explode("=", $item_string);
                    if (count($inhalt) == 2) {
                        if (array_key_exists($inhalt[0], $filterableGetValues)) {
                            if (TypeChecker::check($filterableGetValues[$inhalt[0]], $inhalt[1])) {
                                $this->_arr_find_like[$inhalt[0]] = $inhalt[1];
                            } else {
                                $this->error .= "invalid search value type for" . $inhalt[0] . " , accepted type is: " . $filterableGetValues[$inhalt[0]];
                            }
                        }
                    } else {
                        $this->error .= "invalid search value type for" . $inhalt[0] . " , accepted type is: " . $filterableGetValues[$inhalt[0]];
                        $this->response = Response::badRequest($this->error);
                        return false;
                    }
                }
            }
            if ($this->error) {
                $this->response = Response::badRequest($this->error);
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<string> $sortableGetValues
     * @example $this->request->sortable(['email','id'])
     * @return bool  with response
     */
    public function sortable(array $sortableGetValues): bool
    {
        if (isset($this->get["sort_by_asc"])) {
            if (is_string($this->get["sort_by_asc"]) && strlen($this->get["sort_by_asc"]) > 0) {
                if (in_array($this->get["sort_by_asc"], $sortableGetValues)) {
                    $this->_sort_by_asc = $this->get["sort_by_asc"];
                } else {
                    $this->error .= "invalid search value type for" . $this->get["sort_by_asc"];
                    $this->response = Response::badRequest($this->error);
                    return false;
                }

                if ($this->error) {
                    $this->response = Response::badRequest($this->error);
                    return false;
                }
            }
        }
        if (isset($this->get["sort_by"])) {
            if (is_string($this->get["sort_by"]) && strlen($this->get["sort_by"]) > 0) {
                if (in_array($this->get["sort_by"], $sortableGetValues)) {
                    $this->_sort_by = $this->get["sort_by"];
                } else {
                    $this->error .= "invalid search value type for " . $this->get["sort_by"];
                    $this->response = Response::badRequest($this->error);
                    return false;
                }
                if ($this->error) {
                    $this->response = Response::badRequest($this->error);
                    return false;
                }
            }
        }
        return true;
    }

    public function setPageNumber(): bool
    {
        if (isset($this->get["page_number"])) {
            $get_page_number = $this->get["page_number"];
            $result = is_numeric($get_page_number);
            if ($result === false) {
                $this->error .= "page_number shall be integer";
                $this->response = Response::badRequest($this->error);
                return false;
            }
            $number = (int) $get_page_number;
            if ($number < 1) {
                $this->error .= "per_number shall be positive, at least 1";
                $this->response = Response::badRequest($this->error);
                return false;
            }
            $this->_pageNumber = $number;
        }
        return true;
    }

    public function setPerPage(): bool
    {
        if (isset($this->get["per_page"])) {
            $get_per_page = $this->get["per_page"];
            if (!is_numeric($get_per_page)) {
                $this->error .= "per_page shall be integer";
                $this->response = Response::badRequest($this->error);
                return false;
            }
            $result = (int) $get_per_page;
            if ($result < 1) {
                $this->error .= "per_page shall be positive, at least 1";
                $this->response = Response::badRequest($this->error);
                return false;
            }
            $this->_per_page = $result;
        }
        return true;
    }

    public function getPageNumber(): int
    {
        return $this->_pageNumber;
    }

    public function getPerPage(): int
    {
        return $this->_per_page;
    }

    /**
     * Summary of getFilterable
     * @return array<mixed>
     */
    public function getFilterable(): array
    {
        return $this->_arr_filterBy;
    }

    /**
     * Summary of getFindable
     * @return array<mixed>
     */
    public function getFindable(): array
    {
        return $this->_arr_find_like;
    }

    /**
     * return sort by
     * @return string|null
     */
    public function getSortable(): string|null
    {
        return $this->_sort_by;
    }

    /**
     * return sort by asc
     * @return string|null
     */
    public function getSortableAsc(): string|null
    {
        return $this->_sort_by_asc;
    }
}

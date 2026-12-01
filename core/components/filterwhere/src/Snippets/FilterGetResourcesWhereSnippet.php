<?php
/**
 * FilterGetResourcesWhere Snippet
 *
 * @package filterwhere
 * @subpackage snippet
 */

namespace TreehillStudio\FilterWhere\Snippets;

use DateTimeImmutable;
use Exception;
use TreehillStudio\FilterWhere\Helper\Geocode;
use xPDO;

class FilterGetResourcesWhereSnippet extends Snippet
{
    /** @var array $values */
    public $values;

    /**
     * Get default snippet properties.
     *
     * @return array
     */
    public function getDefaultProperties()
    {
        return [
            'fields::associativeJson' => '',
            'options::associativeJson' => '',
            'where::associativeJson' => '',
            'emptyRedirect' => '',
            'toPlaceholder' => '',
            'varName::allowedVarName' => 'REQUEST',
            'type' => 'where'
        ];
    }

    /**
     * Execute the snippet and return the result.
     *
     * @return string
     * @throws /Exception
     */
    public function execute()
    {
        $where = $this->getProperty('where');
        if (!$where) {
            $where = [];
        }
        $emptyRedirect = $this->getProperty('emptyRedirect');
        $toPlaceholder = $this->getProperty('toPlaceholder');
        $fields = $this->getProperty('fields', []);
        $type = $this->getProperty('type');

        $this->values = [];
        switch ($this->getProperty('varName')) {
            case 'GET':
                $this->values = $_GET;
                break;
            case 'POST':
                $this->values = $_POST;
                break;
            case 'REQUEST':
                $this->values = $_REQUEST;
        }

        // URL parameter
        foreach ($fields as $key => $field) {
            $key = trim($key);
            $field = array_pad(explode('::', $field), 3, '');
            // Don't use $modx->getOption here, it falls back to the system settings
            $value = array_key_exists($key, $this->values) ? $this->values[$key] : false;
            if (is_array($value)) {
                // Nested arrays in the request are ignored
                $value = array_filter($value, 'is_scalar') ?: false;
            }
            $phValue = ($value !== false) ? $this->stripTags($value) : '';
            $junction = $field[2];
            if ($type == 'having') {
                $operator = $field[1] ?: '=';
            } else {
                $operator = $field[1] ? ':' . $field[1] : ':=';
            }

            // The GEOCODE field contains the latitude and longitude field separated by ||
            $subfields = ($field[1] == 'GEOCODE') ? [$field[0]] : explode(',', $field[0]);
            $subwhere = [];
            foreach ($subfields as $subfield) {
                if ($type == 'having') {
                    $this->setHaving($subwhere, $key, $subfield, $value, $phValue, $operator, empty($subwhere) ? '' : 'OR');
                } else {
                    $conditions = [];
                    $this->setWhere($conditions, $key, $subfield, $value, $phValue, $operator);
                    foreach (array_filter($conditions) as $condition) {
                        $subwhere[] = empty($subwhere) ? $condition : $this->orCondition($condition, $subfield);
                    }
                }
            }

            $subwhere = array_filter($subwhere);
            if (!empty($subwhere)) {
                if ($type == 'having') {
                    // The first condition must not start with a junction
                    $junction = empty($where) ? '' : ($junction ?: 'AND');
                    $clause = trim(implode(' ', $subwhere));
                    if (count($subwhere) > 1) {
                        $clause = '(' . $clause . ')';
                    }
                    $where[] = trim($junction . ' ' . $clause);
                } else {
                    if (strtoupper($junction) == 'OR') {
                        // xPDO only uses the junction of the first condition in a group, so it can't be nested deeper
                        $subwhere = array_merge($this->orCondition($subwhere[0], $subfields[0]), array_slice($subwhere, 1));
                    }
                    $where[] = $subwhere;
                }
            }
        }

        if (empty($where) && $emptyRedirect) {
            $this->modx->sendRedirect($this->modx->makeUrl($emptyRedirect));
        }

        if ($type == 'having') {
            // Encode the clause as JSON, because the quoted values can contain quotes and backslashes
            $output = ($where) ? json_encode([str_replace(['[[', ']]'], ['[ [', '] ]'], trim(implode(' ', $where)))], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '';
        } else {
            $output = str_replace(['[[', ']]'], ['[ [', '] ]'], json_encode($where));
        }
        $output = str_replace(['[[', ']]'], ['[ [', '] ]'], $output);

        if ($toPlaceholder) {
            $this->modx->setPlaceholder($toPlaceholder, $output);
            $output = '';
        }
        return $output;
    }

    /**
     * Recursive wrapper for $modx->stripTags
     *
     * @param array|string $value
     * @return array|string
     */
    private function stripTags($value)
    {
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $value[$k] = $this->stripTags($v);
            }
        } else {
            $value = $this->modx->stripTags($value);
            $value = htmlspecialchars($value);
        }
        return $value;
    }

    /**
     * Add a value to the where clause and set a filtered placeholder
     *
     * @param array $having
     * @param string $option
     * @param string $field
     * @param string|array $value
     * @param string|array|null $phValue
     * @param string $operator
     * @param string $junction
     */
    private function setHaving(array &$having, string $option, string $field, $value, $phValue = null, string $operator = '=', string $junction = '')
    {
        $phValue = is_null($phValue) ? $value : $phValue;
        if ($value !== false && $value !== '') {
            if (is_array($value)) {
                if ($operator == '=' || $operator == 'IN') {
                    $having[] = "$junction $field IN (" . implode(',', array_map(function ($string) {
                            return $this->modx->quote((string)$string);
                        }, $value)) . ")";
                    $this->modx->setPlaceholder($option . '_value', json_encode($phValue));
                } elseif ($this->filterwhere->getOption('debug')) {
                    $this->modx->log(xPDO::LOG_LEVEL_ERROR, 'Operator can\'t be different than `=` or `IN` with an array value');
                }
            } else {
                switch ($operator) {
                    case 'LIKE':
                        $having[] = $this->havingLike($junction, $field, $operator, $value);
                        break;
                    case 'RANGE':
                        $having[] = $this->havingRange($junction, $field, $value);
                        break;
                    case 'DATE':
                        $having[] = $this->havingDate($junction, $field, $value);
                        break;
                    case 'DATERANGE':
                        $having[] = $this->havingDaterange($junction, $field, $value);
                        break;
                    case 'TIMERANGE':
                        $having[] = $this->havingTimerange($junction, $field, $value);
                        break;
                    case 'GEOCODE':
                        $having[] = $this->havingGeocode($junction, $field, $value);
                        break;
                    default:
                        $having[] = $this->havingValue($junction, $field, $operator, $value);
                        break;
                }
                $this->modx->setPlaceholder($option . '_value', $phValue);
            }
        }
    }

    /**
     * @param string $junction
     * @param string $field
     * @param string $operator
     * @param string $value
     * @return string
     */
    private function havingLike(string $junction, string $field, string $operator, string $value): string
    {
        return "$junction $field $operator " . $this->modx->quote('%' . $value . '%');
    }

    /**
     * @param string $junction
     * @param string $field
     * @param string $value
     * @return string
     */
    private function havingRange(string $junction, string $field, string $value): string
    {
        $separator = $this->modx->getOption('rangeseparator', $this->getProperty('options'), '-', true);
        $range = array_map('trim', explode($separator, $value));
        $start = (isset($range[0]) && $range[0] != '') ? intval($range[0]) : null;
        $end = (isset($range[1]) && $range[1] != '') ? intval($range[1]) : null;
        if (!is_null($start) && !is_null($end)) {
            $having = "$junction ($field >= $start AND $field < $end)";
        } elseif (!is_null($start)) {
            $having = "$junction $field >= $start";
        } elseif (!is_null($end)) {
            $having = "$junction $field < $end";
        } else {
            $having = $junction . ' 0 = 1';
        }
        return $having;
    }

    /**
     * @param string $junction
     * @param string $field
     * @param string $value
     * @return string
     */
    private function havingDate(string $junction, string $field, string $value): string
    {
        try {
            $format = $this->modx->getOption('dateformat', $this->getProperty('options'), 'Y-m-d H:i:s', true);
            $start = new DateTimeImmutable($value);
            $end = $start->modify('+1 day');
            $start = ($format === 'unixtime') ? $start->getTimestamp() : $this->modx->quote($start->format($format));
            $end = ($format === 'unixtime') ? $end->getTimestamp() : $this->modx->quote($end->format($format));
            $having = "$junction ($field >= $start AND $field < $end)";
        } catch (Exception $e) {
            $having = $junction . ' 0 = 1';
        }
        return $having;
    }

    /**
     * @param string $junction
     * @param string $field
     * @param string $value
     * @return string
     */
    private function havingDaterange(string $junction, string $field, string $value): string
    {
        try {
            $separator = $this->modx->getOption('daterangeseparator', $this->getProperty('options'), '-', true);
            $format = $this->modx->getOption('dateformat', $this->getProperty('options'), 'Y-m-d H:i:s', true);
            $daterange = array_map('trim', explode($separator, $value));
            $start = (!empty($daterange[0])) ? new DateTimeImmutable($daterange[0]) : null;
            $end = (!empty($daterange[1])) ? $this->getRangeEnd($daterange[1]) : null;
            $start = ($start) ? (($format === 'unixtime') ? $start->getTimestamp() : $this->modx->quote($start->format($format))) : $start;
            $end = ($end) ? (($format === 'unixtime') ? $end->getTimestamp() : $this->modx->quote($end->format($format))) : $end;
            if ($start && $end) {
                $having = "$junction ($field >= $start AND $field < $end)";
            } elseif ($start) {
                $having = "$junction $field >= $start";
            } elseif ($end) {
                $having = "$junction $field < $end";
            } else {
                $having = $junction . ' 0 = 1';
            }
        } catch (Exception $e) {
            $having = $junction . ' 0 = 1';
        }
        return $having;
    }

    /**
     * @param string $junction
     * @param string $field
     * @param string $value
     * @return string
     */
    private function havingTimerange(string $junction, string $field, string $value): string
    {
        try {
            $separator = $this->modx->getOption('timerangeseparator', $this->getProperty('options'), '-', true);
            $timerange = array_map('trim', explode($separator, $value));
            $start = (isset($timerange[0]) && $timerange[0] !== '') ? (int)$timerange[0] : null;
            $end = (isset($timerange[1]) && $timerange[1] !== '') ? (int)$timerange[1] : null;
            if (!is_null($start) && !is_null($end)) {
                $having = "$junction (HOUR($field) >= $start AND HOUR($field) < $end)";
            } elseif (!is_null($start)) {
                $having = "$junction HOUR($field) >= $start";
            } elseif (!is_null($end)) {
                $having = "$junction HOUR($field) < $end";
            } else {
                $having = $junction . ' 0 = 1';
            }
        } catch (Exception $e) {
            $having = $junction . ' 0 = 1';
        }
        return $having;
    }

    /**
     * @param string $junction
     * @param string $field
     * @param string $value
     * @return string
     */
    private function havingGeocode(string $junction, string $field, string $value): string
    {
        $geolocation = new Geocode($this->modx);
        try {
            $location = $geolocation->geocode($value);
            $distance = intval($this->filterwhere->getOption('distance', $this->values, $this->modx->getOption('distance', $this->getProperty('options'), '0', true)));
            $locationFields = explode('||', $field);
            if ($location && $distance && count($locationFields) > 1) {
                $locality = $location->first()->getCoordinates();
                $latitude = number_format($locality->getLatitude(), 10, '.', '');
                $longitude = number_format($locality->getLongitude(), 10, '.', '');
                $having = $junction . " ROUND(6371 * acos(" .
                    "cos(radians($latitude)) * " .
                    "cos(radians($locationFields[0])) * " .
                    "cos(radians($locationFields[1]) - radians($longitude)) + " .
                    "sin(radians($latitude)) * " .
                    "sin(radians($locationFields[0]))" .
                    "), 2) < $distance";
            } else {
                $having = '';
            }
            $this->modx->setPlaceholder('distance_value', $distance);
        } catch (\Geocoder\Exception\Exception $e) {
            if ($this->filterwhere->getOption('debug')) {
                $this->modx->log(xPDO::LOG_LEVEL_ERROR, 'Geocoder issue: ' . $e->getMessage());
            }
            $having = $junction . ' 0 = 1';
        }
        return $having;
    }

    /**
     * @param string $junction
     * @param string $field
     * @param string $operator
     * @param string $value
     * @return string
     */
    private function havingValue(string $junction, string $field, string $operator, string $value): string
    {
        return "$junction $field $operator " . $this->modx->quote($value);
    }

    /**
     * Get the exclusive end of a date range
     *
     * An end date without a time is included in the range, so the range ends at
     * the start of the following day.
     *
     * @param string $value
     * @return DateTimeImmutable
     * @throws Exception
     */
    private function getRangeEnd(string $value): DateTimeImmutable
    {
        $end = new DateTimeImmutable($value);
        // date_parse can't be used, it reports a time for words like today or tomorrow
        $hasTime = preg_match('/\d:\d\d|\d\s*[ap]\.?m|midnight|noon|^@/i', $value);
        if (!$hasTime && $end->format('H:i:s') === '00:00:00') {
            $end = $end->modify('+1 day');
        }
        return $end;
    }

    /**
     * Add an OR junction to an xPDO condition
     *
     * A raw SQL condition can't have a junction in xPDO. It is prefixed with a
     * condition on its own field that doesn't change the result.
     *
     * @param array $condition
     * @param string $field
     * @return array
     */
    private function orCondition(array $condition, string $field): array
    {
        $key = key($condition);
        if (is_int($key)) {
            $field = explode('||', $field)[0];
            return array_merge(['OR:' . $field . ':IS NOT' => null], $condition);
        }
        $value = array_shift($condition);
        return array_merge(['OR:' . $key => $value], $condition);
    }

    /**
     * Add a value to the where clause and set a filtered placeholder
     *
     * @param array $where
     * @param string $option
     * @param string $field
     * @param string|array $value
     * @param string|array|null $phValue
     * @param string $operator
     */
    private function setWhere(array &$where, string $option, string $field, $value, $phValue = null, string $operator = ':=')
    {
        $phValue = is_null($phValue) ? $value : $phValue;
        if ($value !== false && $value !== '') {
            if (is_array($value)) {
                if ($operator == ':=' || $operator == ':IN') {
                    $where[] = [$field . ':IN' => $value];
                    $this->modx->setPlaceholder($option . '_value', json_encode($phValue));
                } elseif ($this->filterwhere->getOption('debug')) {
                    $this->modx->log(xPDO::LOG_LEVEL_ERROR, 'Operator can\'t be different than `=` or `IN` with an array value');
                }
            } else {
                switch ($operator) {
                    case ':LIKE':
                        $where[] = $this->whereLike($field, $operator, $value);
                        break;
                    case ':RANGE':
                        $where[] = $this->whereRange($field, $value);
                        break;
                    case ':DATE':
                        $where[] = $this->whereDate($field, $value);
                        break;
                    case ':DATERANGE':
                        $where[] = $this->whereDaterange($field, $value);
                        break;
                    case ':TIMERANGE':
                        $where[] = $this->whereTimerange($field, $value);
                        break;
                    case ':GEOCODE':
                        $where[] = $this->whereGeocode($field, $value);
                        break;
                    default:
                        $where[] = $this->whereValue($field, $operator, $value);
                        break;
                }
                $this->modx->setPlaceholder($option . '_value', $phValue);
            }
        }
    }

    /**
     * @param string $field
     * @param string $operator
     * @param string $value
     * @return array
     */
    private function whereLike(string $field, string $operator, string $value): array
    {
        $value = str_replace(' ', '%', $value);
        return [$field . $operator => '%' . $value . '%'];
    }

    /**
     * @param string $field
     * @param string $value
     * @return array
     */
    private function whereRange(string $field, string $value): array
    {
        $separator = $this->modx->getOption('rangeseparator', $this->getProperty('options'), '-', true);
        $range = array_map('trim', explode($separator, $value));
        $start = (isset($range[0]) && $range[0] != '') ? intval($range[0]) : null;
        $end = (isset($range[1]) && $range[1] != '') ? intval($range[1]) : null;
        if (!is_null($start) && !is_null($end)) {
            $where = [
                $field . ':>=' => $start,
                'AND:' . $field . ':<' => $end,
            ];
        } elseif (!is_null($start)) {
            $where = [$field . ':>=' => $start];
        } elseif (!is_null($end)) {
            $where = [$field . ':<' => $end];
        } else {
            $where = ['0 = 1'];
        }
        return $where;
    }

    /**
     * @param string $field
     * @param string $value
     * @return array
     */
    private function whereDate(string $field, string $value): array
    {
        try {
            $format = $this->modx->getOption('dateformat', $this->getProperty('options'), 'Y-m-d H:i:s', true);
            $start = new DateTimeImmutable($value);
            $end = $start->modify('+1 day');
            $start = ($format === 'unixtime') ? $start->getTimestamp() : $start->format($format);
            $end = ($format === 'unixtime') ? $end->getTimestamp() : $end->format($format);
            $where = [
                $field . ':>=' => $start,
                $field . ':<' => $end
            ];
        } catch (Exception $e) {
            $where = ['0 = 1'];
        }
        return $where;
    }

    /**
     * @param string $field
     * @param string $value
     * @return array
     */
    private function whereDaterange(string $field, string $value): array
    {
        try {
            $separator = $this->modx->getOption('daterangeseparator', $this->getProperty('options'), '-', true);
            $format = $this->modx->getOption('dateformat', $this->getProperty('options'), 'Y-m-d H:i:s', true);
            $daterange = array_map('trim', explode($separator, $value));
            $start = (!empty($daterange[0])) ? new DateTimeImmutable($daterange[0]) : null;
            $end = (!empty($daterange[1])) ? $this->getRangeEnd($daterange[1]) : null;
            $start = ($start) ? (($format === 'unixtime') ? $start->getTimestamp() : $start->format($format)) : $start;
            $end = ($end) ? (($format === 'unixtime') ? $end->getTimestamp() : $end->format($format)) : $end;
            if ($start && $end) {
                $where = [
                    $field . ':>=' => $start,
                    'AND:' . $field . ':<' => $end,
                ];
            } elseif ($start) {
                $where = [
                    $field . ':>=' => $start,
                ];
            } elseif ($end) {
                $where = [
                    $field . ':<' => $end,
                ];
            } else {
                $where = ['0 = 1'];
            }
        } catch (Exception $e) {
            $where = ['0 = 1'];
        }
        return $where;
    }

    /**
     * @param string $field
     * @param string $value
     * @return array
     */
    private function whereTimerange(string $field, string $value): array
    {
        try {
            $separator = $this->modx->getOption('timerangeseparator', $this->getProperty('options'), '-', true);
            $timerange = array_map('trim', explode($separator, $value));
            $start = (isset($timerange[0]) && $timerange[0] !== '') ? (int)$timerange[0] : null;
            $end = (isset($timerange[1]) && $timerange[1] !== '') ? (int)$timerange[1] : null;
            if (!is_null($start) && !is_null($end)) {
                $where = ['HOUR(' . $field . ') >= ' . $start . ' AND HOUR(' . $field . ') < ' . $end];
            } elseif (!is_null($start)) {
                $where = ['HOUR(' . $field . ') >= ' . $start];
            } elseif (!is_null($end)) {
                $where = ['HOUR(' . $field . ') < ' . $end];
            } else {
                $where = ['0 = 1'];
            }
        } catch (Exception $e) {
            $where = ['0 = 1'];
        }
        return $where;
    }

    /**
     * @param string $field
     * @param string $value
     * @return array
     */
    private function whereGeocode(string $field, string $value): array
    {
        $geolocation = new Geocode($this->modx);
        $distance = 0;
        try {
            $location = $geolocation->geocode($value);
            $distance = intval($this->filterwhere->getOption('distance', $this->values, $this->modx->getOption('distance', $this->getProperty('options'), '0', true)));
            $locationFields = explode('||', $field);
            if ($location && $distance && count($locationFields) > 1) {
                $locality = $location->first()->getCoordinates();
                $latitude = number_format($locality->getLatitude(), 10, '.', '');
                $longitude = number_format($locality->getLongitude(), 10, '.', '');
                $where = [
                    "ROUND(6371 * acos(" .
                    "cos(radians($latitude)) * " .
                    "cos(radians($locationFields[0])) * " .
                    "cos(radians($locationFields[1]) - radians($longitude)) + " .
                    "sin(radians($latitude)) * " .
                    "sin(radians($locationFields[0]))" .
                    "), 2) < $distance"
                ];
            } else {
                $where = [];
            }
        } catch (\Geocoder\Exception\Exception $e) {
            $this->modx->log(xPDO::LOG_LEVEL_ERROR, 'Geocoder issue: ' . $e->getMessage());
            $where = ['0 = 1'];
        }
        $this->modx->setPlaceholder('distance_value', $distance);
        return $where;
    }

    /**
     * @param string $field
     * @param string $operator
     * @param string $value
     * @return array
     */
    private function whereValue(string $field, string $operator, string $value): array
    {
        return [$field . $operator => $value];
    }

    /**
     * @param $value
     * @return string
     */
    public function getAllowedVarName($value)
    {
        if (in_array(strtoupper($value), ['REQUEST', 'GET', 'POST'])) {
            return strtoupper($value);
        } else {
            return 'REQUEST';
        }
    }
}

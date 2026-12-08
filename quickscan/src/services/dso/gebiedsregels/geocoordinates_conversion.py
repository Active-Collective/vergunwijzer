import copy

from pyproj import Transformer
from shapely.geometry import MultiPolygon, Polygon, mapping
from shapely.validation import make_valid


class GeocoordinatesConversion:

    @classmethod
    def convert_coordinates(cls, coord_string):
        coords = list(map(float, coord_string.split()))
        return [[coords[i + 1], coords[i]] for i in range(0, len(coords), 2)]


    @classmethod
    def close_ring(cls, ring):
        if ring[0] != ring[-1]:
            ring.append(ring[0])
        return ring


    @classmethod
    def convert_tuples_to_lists(cls, obj):
        """Recursively convert all tuples in a nested structure to lists."""
        if isinstance(obj, (tuple, list)):
            return [cls.convert_tuples_to_lists(i) for i in obj]
        else:
            return obj


    @classmethod
    def get_geo_dict(cls, list_of_polygons):
        # Step 1: Close rings
        closed_polygons = []
        for polygon in list_of_polygons:
            closed_rings = [cls.close_ring(ring.copy()) for ring in polygon]
            closed_polygons.append(closed_rings)

        # Step 2: Create geometry
        if len(closed_polygons) == 1:
            outer, *holes = closed_polygons[0]
            geom = Polygon(outer, holes)
        else:
            polygons = [Polygon(p[0], p[1:]) for p in closed_polygons]
            geom = MultiPolygon(polygons)

        # Step 3: Fix invalid geometry
        valid_geom = make_valid(geom)

        # Step 4: Handle GeometryCollection by extracting Polygons
        if valid_geom.geom_type == "GeometryCollection":
            polygons = [g for g in valid_geom.geoms if g.geom_type == "Polygon"]
            if not polygons:
                raise ValueError("GeometryCollection has no valid Polygon geometries.")
            valid_geom = MultiPolygon(polygons) if len(polygons) > 1 else polygons[0]

        # Step 5: Build GeoJSON-compatible dict with all tuples converted to lists
        mapped = mapping(valid_geom)
        geojson_geom = {
            "type": mapped["type"],
            "coordinates": cls.convert_tuples_to_lists(mapped["coordinates"])
        }

        return {
            "geo": {
                "geometrie": geojson_geom,
                "spatialOperator": "intersects"
            }
        }


    @classmethod
    def transform_coordinates(cls, coordinates, transformer):
        """Recursively transform coordinates for any geometry type."""

        # Base case: a valid coordinate pair [lon, lat]
        if (
            isinstance(coordinates, list)
            and len(coordinates) == 2
            and all(isinstance(c, (int, float)) for c in coordinates)
        ):
            x, y = transformer.transform(coordinates[0], coordinates[1])
            return [round(x, 3), round(y, 3)]

        # If it's not a pair, but still a list — go deeper
        elif isinstance(coordinates, list):
            return [cls.transform_coordinates(c, transformer) for c in coordinates]

        # If we get here, the structure is malformed (e.g., float encountered unexpectedly)
        raise TypeError(f"Invalid coordinate structure: {coordinates}")


    @classmethod
    def convert_geojson_to_epsg28992(cls, geo_dict):
        """Convert geojson coordinates from EPSG:4326 to EPSG:28992."""
        transformer = Transformer.from_crs("EPSG:4326", "EPSG:28992", always_xy=True)
        geo_dict_transformed = copy.deepcopy(geo_dict)
        geometry = geo_dict_transformed["geo"]["geometrie"]

        geometry["coordinates"] = cls.transform_coordinates(geometry["coordinates"], transformer)

        return geo_dict_transformed


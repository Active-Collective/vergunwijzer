import json
import logging
import os

from pyproj import Transformer
from shapely.geometry import Polygon
from shapely.ops import transform
from shapely.wkt import loads


class BestemmingsplanGeoService:

    @staticmethod
    def get_documentidentificaties(coordinates):

        return BestemmingsplanGeoService.get_documentidentificaties_for_geometry(
            Polygon(coordinates)
        )

    @staticmethod
    def get_documentidentificaties_for_geometry(input_geometry):

        # Define transformer for WGS84 to Amersfoort / RD New
        transformer = Transformer.from_crs("EPSG:4326", "EPSG:28992", always_xy=True)

        input_geometry = transform(transformer.transform, input_geometry)

        # Directory containing JSON files
        base_path = os.path.dirname(os.path.abspath(__file__))
        # check if the path exists or create geometries folder
        if not os.path.exists(f"{base_path}/../../data"):
            os.makedirs(f"{base_path}/../../data")
        if not os.path.exists(f"{base_path}/../../data/geometries"):
            os.makedirs(f"{base_path}/../../data/geometries")

        #return error if the path does not exist
        if not os.path.exists(f"{base_path}/../../data/geometries"):
            return {"error": "Geometries folder does not exist."}

        directory_path = f"{base_path}/../../data/geometries"


        # List to store identificaties with intersections
        intersecting_identifications = []

        # Iterate through all JSON files in the directory
        for filename in os.listdir(directory_path):
            if filename.endswith(".json"):
                filepath = os.path.join(directory_path, filename)

                # Open and parse the JSON file
                with open(filepath) as f:
                    data = json.load(f)

                    # Extract geometry from JSON (POLYGON or MULTIPOLYGON)
                    if 'geometrie' in data and 'identificatie' in data:
                        geo_data = data['geometrie']
                        try:
                            # Parse geometry as WKT
                            geom = loads(geo_data)

                            # Check intersection with input polygon
                            if input_geometry.intersects(geom):
                                intersecting_identifications.append(data['identificatie'])
                        except Exception as e:
                            logging.warning("Error processing %s: %s", filename, type(e).__name__)

        # return identificaties with intersections
        return intersecting_identifications
